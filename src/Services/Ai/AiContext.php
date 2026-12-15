<?php
declare(strict_types=1);

namespace Chat\Services\Ai;

/** Lo que el agente necesita saber y poder hacer sobre "la conversacion" (real o de prueba). */
interface AiContext
{
    /** Telefono de WhatsApp de quien escribe (solo digitos). */
    public function phone(): string;

    /** Cliente ya identificado en esta conversacion: ['doc'=>..., 'name'=>...] o null. */
    public function customer(): ?array;

    /** Asocia el telefono al cliente (en la prueba solo lo recuerda). */
    public function linkCustomer(string $doc, string $how): void;

    /** Quita la identificacion (el cliente dijo que ese no es el titular). */
    public function unlinkCustomer(): void;

    /**
     * Crea una orden de servicio para el cliente identificado.
     * @return array{order_id?:string, existing?:bool, error?:string}
     */
    public function createServiceOrder(string $observaciones, string $contratoId, string $evidence = ''): array;

    /** Pasa la conversacion a una persona. $area: soporte | administracion | ventas | otro. */
    public function handoff(string $area, string $summary): void;

    public function isTest(): bool;
}
