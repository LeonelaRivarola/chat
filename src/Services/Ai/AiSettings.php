<?php
declare(strict_types=1);

namespace Chat\Services\Ai;

use Chat\Core\ApiException;
use Chat\Core\Db;
use Chat\Integrations\Ai\LlmClient;

/** Configuracion de la IA editable desde Administracion > IA (tabla settings). La clave de la API queda en .env. */
final class AiSettings
{
    public const DEFAULTS = [
        'ai_enabled' => '0',
        'ai_company' => '',
        'ai_instructions' => '',
        'ai_reasoning' => 'low',
        'ai_dept_support' => '',
        'ai_dept_billing' => '',
        'ai_dept_sales' => '',
        'ai_outage_group' => '',
        'ai_hours' => '',
        'ai_human' => '1',
        'ai_human_typos' => '1',
    ];
    private const REASONING = ['low', 'medium', 'high'];

    private static ?array $cache = null;

    public static function all(bool $fresh = false): array
    {
        if (self::$cache === null || $fresh) {
            $vals = self::DEFAULTS;
            try {
                $rows = Db::all("SELECT k, v FROM settings WHERE k LIKE 'ai\\_%'");
            } catch (\PDOException $e) {
                // Sin la migracion 005 todavia: la IA queda apagada y el resto del chat sigue funcionando.
                if (($e->errorInfo[0] ?? '') !== '42S02') {
                    throw $e;
                }
                $rows = [];
            }
            foreach ($rows as $r) {
                if (array_key_exists($r['k'], $vals)) {
                    $vals[$r['k']] = (string) $r['v'];
                }
            }
            self::$cache = $vals;
        }
        return self::$cache;
    }

    public static function get(string $k): string
    {
        return self::all()[$k] ?? (self::DEFAULTS[$k] ?? '');
    }

    /** IA encendida en el panel Y con clave configurada. */
    public static function active(bool $fresh = false): bool
    {
        return self::all($fresh)['ai_enabled'] === '1' && LlmClient::isConfigured();
    }

    public static function save(array $in): array
    {
        $cur = self::all(true);
        $new = $cur;
        if (array_key_exists('enabled', $in)) {
            $new['ai_enabled'] = !empty($in['enabled']) && $in['enabled'] !== '0' ? '1' : '0';
        }
        if (array_key_exists('company', $in)) {
            $new['ai_company'] = mb_substr(trim((string) $in['company']), 0, 120);
        }
        if (array_key_exists('instructions', $in)) {
            $txt = trim((string) $in['instructions']);
            if (mb_strlen($txt) > 8000) {
                throw new ApiException('Las instrucciones superan los 8000 caracteres. Lo extenso va en la base de conocimiento.');
            }
            $new['ai_instructions'] = $txt;
        }
        if (array_key_exists('reasoning', $in)) {
            $r = (string) $in['reasoning'];
            if (!in_array($r, self::REASONING, true)) {
                throw new ApiException('Nivel de razonamiento invalido.');
            }
            $new['ai_reasoning'] = $r;
        }
        foreach (['dept_support', 'dept_billing', 'dept_sales'] as $k) {
            if (array_key_exists($k, $in)) {
                $v = $in[$k] === null || $in[$k] === '' ? '' : (string) (int) $in[$k];
                if ($v !== '' && !Db::val('SELECT id FROM departments WHERE id = ?', [(int) $v])) {
                    throw new ApiException('Departamento invalido.');
                }
                $new['ai_' . $k] = $v;
            }
        }
        if (array_key_exists('outage_group', $in)) {
            $g = trim((string) $in['outage_group']);
            if ($g !== '' && !preg_match('/^[\w.-]{5,60}@g\.us$/', $g)) {
                throw new ApiException('Grupo invalido.');
            }
            $new['ai_outage_group'] = $g;
        }
        foreach (['human', 'human_typos'] as $k) {
            if (array_key_exists($k, $in)) {
                $new['ai_' . $k] = !empty($in[$k]) && $in[$k] !== '0' ? '1' : '0';
            }
        }
        if (array_key_exists('hours', $in) && is_array($in['hours'])) {
            $new['ai_hours'] = BusinessHours::toJson(BusinessHours::normalize($in['hours']));
        }
        foreach ($new as $k => $v) {
            if ($v !== $cur[$k]) {
                Db::exec('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
            }
        }
        Wake::ping(); // el servicio de la IA relee la configuracion enseguida
        return self::all(true);
    }
}
