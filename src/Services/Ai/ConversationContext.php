<?php
declare(strict_types=1);

namespace Chat\Services\Ai;

use Chat\Core\Db;
use Chat\Services\CustomerService;

/** Contexto real: una conversacion de WhatsApp. */
final class ConversationContext implements AiContext
{
    public ?string $handoffArea = null;

    public function __construct(private int $convId, private ?CustomerService $customers = null)
    {
    }

    private function row(): array
    {
        return Db::one(
            'SELECT ct.phone, ct.customer_doc, ct.customer_name, ct.customer_link_source FROM conversations c JOIN contacts ct ON ct.id = c.contact_id WHERE c.id = ?',
            [$this->convId]
        ) ?? [];
    }

    public function phone(): string
    {
        return (string) ($this->row()['phone'] ?? '');
    }

    public function customer(): ?array
    {
        $r = $this->row();
        // Una asociacion automatica sin verificar (GR_AUTO_LINK) no cuenta: la IA vuelve a verificar antes de dar datos.
        if (empty($r['customer_doc']) || ($r['customer_link_source'] ?? '') === 'whatsapp') {
            return null;
        }
        return ['doc' => (string) $r['customer_doc'], 'name' => (string) ($r['customer_name'] ?: 'cliente')];
    }

    public function linkCustomer(string $doc, string $how): void
    {
        ($this->customers ?? new CustomerService())->link($this->convId, $doc, 'ai', null, $how);
    }

    public function unlinkCustomer(): void
    {
        $r = Db::one('SELECT ct.id, ct.customer_name, ct.customer_doc FROM conversations c JOIN contacts ct ON ct.id = c.contact_id WHERE c.id = ?', [$this->convId]);
        if (!$r || !$r['customer_doc']) {
            return;
        }
        Db::exec('UPDATE contacts SET customer_ref = NULL, customer_doc = NULL, customer_number = NULL, customer_name = NULL,
                         customer_linked_at = NULL, customer_linked_by = NULL, customer_link_source = NULL WHERE id = ?', [$r['id']]);
        Db::exec("INSERT INTO internal_notes (conversation_id, operator_id, kind, body) VALUES (?, NULL, 'system', ?)",
            [$this->convId, 'La IA quito la asociacion con ' . ($r['customer_name'] ?: $r['customer_doc']) . ': el cliente dijo que no es el titular']);
    }

    public function createServiceOrder(string $observaciones, string $contratoId, string $evidence = ''): array
    {
        $svc = $this->customers ?? new CustomerService();
        try {
            $contact = $svc->linkedCustomer($this->convId);
            $doc = (string) $contact['customer_doc'];
            $p = $svc->gr()->profile($doc, false, true);
            $ids = [];   // contratos con conexion ("310625", o "2:310625" si es de otra empresa)
            foreach ($p['contratos'] as $k) {
                if ($k['conexiones']) { $ids[] = (string) ($k['key'] ?? $k['id']); }
            }
            $ids = $ids ?: array_map(static fn ($k) => (string) ($k['key'] ?? $k['id']), $p['contratos']);
            if ($contratoId === '' && count($ids) > 1) {
                return ['error' => 'El cliente tiene varios contratos (' . implode(', ', $ids) . '): pregunta en que domicilio es el problema e indica contrato_id.'];
            }
            $contrato = $contratoId !== '' ? $contratoId : ($ids[0] ?? '');
            if ($contrato === '' || !in_array($contrato, $ids, true)) {
                return ['error' => 'Contrato invalido.'];
            }
            // Si el contrato ya tiene una orden Pendiente o Confirmada (de cualquier fecha), no se crea otra.
            if ($open = $svc->openOrders($doc, $contrato)) {
                return ['existing' => true, 'order_id' => $open[0]['id'], 'estado' => $open[0]['estado_label'], 'creado' => $open[0]['creado']];
            }
            $r = $svc->gr()->createServiceOrder($doc, $contrato, $observaciones);
        } catch (\Throwable $e) {
            return ['error' => mb_substr($e->getMessage(), 0, 200)];
        }
        Db::exec("INSERT INTO internal_notes (conversation_id, operator_id, kind, body) VALUES (?, NULL, 'system', ?)",
            [$this->convId, 'La IA creo la orden de servicio #' . $r['order_id'] . ' (contrato ' . $contrato . ($svc->gr()->isMulti() ? ', ' . $r['empresa'] : '') . '): ' . mb_substr($observaciones, 0, 300)
                . ($evidence !== '' ? " · Motivo (estado de la conexion al crearla): " . mb_substr(ltrim($evidence, '- '), 0, 700) : '')]);
        return ['order_id' => (string) $r['order_id']];
    }

    public function handoff(string $area, string $summary): void
    {
        $this->handoffArea = $area;
        $dept = match ($area) {
            'soporte' => AiSettings::get('ai_dept_support'),
            'administracion' => AiSettings::get('ai_dept_billing'),
            'ventas' => AiSettings::get('ai_dept_sales'),
            default => '',
        };
        Db::exec(
            "UPDATE conversations SET ai_paused = 1, ai_pending_at = NULL, status = 'open', unread_count = GREATEST(unread_count, 1),
                    department_id = COALESCE(?, department_id) WHERE id = ?",
            [$dept !== '' ? (int) $dept : null, $this->convId]
        );
        \Chat\Services\Episodes::handoff($this->convId, $area);
        Db::exec("INSERT INTO internal_notes (conversation_id, operator_id, kind, body) VALUES (?, NULL, 'system', ?)",
            [$this->convId, 'La IA derivo la conversacion a ' . $area . ($summary !== '' ? ': ' . $summary : '')]);
    }

    public function isTest(): bool
    {
        return false;
    }
}
