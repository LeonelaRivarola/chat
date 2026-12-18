<?php
declare(strict_types=1);

namespace Chat\Services\Ai;

/**
 * "Modo humano" de la IA (Administracion > IA). Con Evolution/Baileys, WhatsApp desconfia de las cuentas que responden
 * "demasiado perfecto": lectura instantanea, sin "escribiendo...", respuestas en el mismo segundo y textos impecables.
 * Este modo:
 *  - marca como leidos los mensajes del cliente recien un momento antes de responder (no al instante);
 *  - muestra "escribiendo..." durante un tiempo proporcional al largo de la respuesta (con variacion al azar);
 *  - parte una respuesta larga en dos o tres mensajes, como escribe una persona;
 *  - con "imperfecciones": a veces empieza en minuscula, omite el punto final, olvida alguna tilde o comete un error
 *    de tipeo menor. Nunca toca numeros, links, mails, montos, nombres propios ni palabras cortas.
 */
final class HumanMode
{
    public static function enabled(): bool
    {
        return AiSettings::get('ai_human') !== '0';
    }

    public static function typosEnabled(): bool
    {
        return self::enabled() && AiSettings::get('ai_human_typos') !== '0';
    }

    /** Pausa antes de "leer" el mensaje (ms). */
    public static function readDelayMs(bool $busy = false): int
    {
        return $busy ? random_int(300, 900) : random_int(800, 2500);
    }

    /** Tiempo de "escribiendo..." para un texto (ms): ~6 a 9 caracteres por segundo, entre 1,5 y 10 segundos. */
    public static function typingMs(string $text, bool $busy = false): int
    {
        $cps = random_int(60, 90) / 10;
        $ms = (int) (mb_strlen($text) / $cps * 1000) + random_int(-400, 600);
        $ms = max(1500, min(10000, $ms));
        return $busy ? (int) max(1000, $ms * 0.4) : $ms;   // con varias conversaciones esperando, se apura
    }

    /**
     * Parte una respuesta larga en mensajes (por parrafos; si no hay, por oraciones), como mucho 3.
     * @return list<string>
     */
    public static function split(string $text): array
    {
        $text = trim($text);
        if (mb_strlen($text) < 160) {
            return [$text];
        }
        $parts = array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/u', $text) ?: []), static fn ($p) => $p !== ''));
        if (count($parts) < 2) {
            // Por oraciones: se corta en el punto mas cercano a la mitad, sin romper links ni numeros.
            if (!preg_match_all('/(?<=[.!?])\s+(?=[A-ZÁÉÍÓÚÑ¿¡])/u', $text, $m, PREG_OFFSET_CAPTURE)) {
                return [$text];
            }
            $half = strlen($text) / 2;
            $best = null;
            foreach ($m[0] as [$sep, $off]) {
                if ($best === null || abs($off - $half) < abs($best[1] - $half)) {
                    $best = [$sep, $off];
                }
            }
            $a = trim(substr($text, 0, $best[1]));
            $b = trim(substr($text, $best[1]));
            return (mb_strlen($a) < 40 || mb_strlen($b) < 40) ? [$text] : [$a, $b];
        }
        if (count($parts) > 3) {
            $parts = [$parts[0], $parts[1], implode("\n\n", array_slice($parts, 2))];
        }
        return $parts;
    }

    /** Pequenas imperfecciones de escritura (con probabilidad: la mayoria de los mensajes salen casi intactos). */
    public static function imperfect(string $text, ?callable $rand = null): string
    {
        $rand ??= static fn (int $pct): bool => random_int(1, 100) <= $pct;
        // Partes que nunca se tocan: links, mails, numeros/montos/codigos, y lo que esta entre comillas.
        $protect = '/(https?:\/\/\S+|www\.\S+|\S+@\S+|\S*\d\S*|"[^"]*"|«[^»]*»)/u';
        $chunks = preg_split($protect, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $typoDone = false;
        $accentsDropped = 0;
        foreach ($chunks as $i => &$c) {
            if ($i % 2 === 1) {
                continue;   // protegido
            }
            $c = preg_replace_callback('/\b[\p{L}]+\b/u', static function ($m) use ($rand, &$typoDone, &$accentsDropped) {
                $w = $m[0];
                $len = mb_strlen($w);
                // Nombres propios y siglas (con mayuscula adentro de la oracion): intactos.
                if ($len < 4 || preg_match('/\p{Lu}/u', mb_substr($w, 1)) || preg_match('/^\p{Lu}/u', $w)) {
                    return $w;
                }
                // Alguna tilde olvidada (como mucho dos por mensaje).
                if ($accentsDropped < 2 && preg_match('/[áéíóú]/u', $w) && $rand(12)) {
                    $accentsDropped++;
                    return strtr($w, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
                }
                // Un error de tipeo menor como mucho por mensaje: dos letras del medio invertidas, o una letra repetida.
                if (!$typoDone && $len >= 6 && preg_match('/^[a-zñ]+$/u', $w) && $rand(6)) {
                    $typoDone = true;
                    $chars = mb_str_split($w);
                    $p = random_int(1, $len - 3);
                    if ($rand(50)) {
                        [$chars[$p], $chars[$p + 1]] = [$chars[$p + 1], $chars[$p]];
                    } else {
                        array_splice($chars, $p, 0, [$chars[$p]]);
                    }
                    return implode('', $chars);
                }
                return $w;
            }, $c) ?? $c;
        }
        unset($c);
        $out = implode('', $chunks);
        // Sin punto final, a veces (si no termina en link o numero).
        if ($rand(45) && preg_match('/[\p{L})]\.$/u', $out)) {
            $out = mb_substr($out, 0, -1);
        }
        // Empieza en minuscula, a veces (si la primera palabra no es un nombre: se mira que siga en minuscula).
        $company = trim(AiSettings::get('ai_company'));
        if ($rand(25) && preg_match('/^(\p{Lu})(\p{Ll}+)\b/u', $out, $m) && ($company === '' || !str_starts_with($out, $company))) {
            $out = mb_strtolower($m[1]) . mb_substr($out, 1);
        }
        return $out;
    }
}
