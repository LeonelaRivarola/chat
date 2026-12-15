<?php
declare(strict_types=1);

namespace Chat\Integrations\Contracts;

/**
 * Contrato comun de los adaptadores de datos de abonados (Gestion Real, OLT Cloud, futuras APIs).
 *
 * Cada adaptador devuelve datos en un formato unificado para el panel derecho del chat.
 * Mientras un adaptador no tenga API/credenciales, isAvailable() es false y el panel
 * muestra la tarjeta en gris ("no conectado"). NO se simulan datos.
 */
interface CustomerProvider
{
    /** Identificador corto: 'gestion_real', 'olt_cloud'... */
    public function key(): string;

    public function label(): string;

    /** true solo si esta configurado y operativo. */
    public function isAvailable(): bool;

    /**
     * Busca abonados por telefono (digitos). Devuelve una lista de coincidencias:
     * [['ref' => string, 'name' => string, 'extra' => array], ...]
     * Si hay mas de una, el operador elige; nunca se asocia automaticamente con ambiguedad.
     *
     * @return list<array{ref:string,name:string,extra?:array}>
     */
    public function findByPhone(string $phoneDigits): array;

    /**
     * Tarjetas de informacion de un abonado ya asociado.
     * Cada tarjeta: ['title'=>string, 'level'=>'ok'|'warn'|'bad'|'unknown', 'rows'=>[['label'=>..,'value'=>..]]]
     *
     * @return list<array{title:string,level:string,rows:list<array{label:string,value:string}>}>
     */
    public function cards(string $customerRef): array;
}
