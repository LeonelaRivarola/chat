<?php
declare(strict_types=1);

namespace Chat\Services\Ai;

use Chat\Services\CustomerService;

/**
 * Contexto de la consola de prueba (Administracion > IA): consulta Gestion Real y OLT Cloud de verdad,
 * pero no asocia telefonos, no deriva ni escribe en ninguna conversacion. El estado vuelve al navegador.
 */
final class TestContext implements AiContext
{
    public ?string $handoffArea = null;
    public string $handoffSummary = '';
    public ?string $order = null;

    public function __construct(private string $phone, private ?array $customer)
    {
    }

    public function phone(): string
    {
        return $this->phone;
    }

    public function customer(): ?array
    {
        return $this->customer;
    }

    public function linkCustomer(string $doc, string $how): void
    {
        $c = (new CustomerService())->gr()->findByDocument($doc);
        $this->customer = ['doc' => $doc, 'name' => (string) ($c['name'] ?? 'cliente')];
    }

    public function unlinkCustomer(): void
    {
        $this->customer = null;
    }

    public function createServiceOrder(string $observaciones, string $contratoId, string $evidence = ''): array
    {
        $this->order = $observaciones;
        return ['order_id' => '(prueba: no se creo)'];
    }

    public function handoff(string $area, string $summary): void
    {
        $this->handoffArea = $area;
        $this->handoffSummary = $summary;
    }

    public function isTest(): bool
    {
        return true;
    }

    public function state(): array
    {
        return ['customer' => $this->customer];
    }
}
