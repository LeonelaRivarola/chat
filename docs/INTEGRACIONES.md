# Integraciones: Gestion Real y OLT Cloud (hechas), IA (pendiente)

Las integraciones se agregan sin tocar el nucleo del chat gracias a la capa de adaptadores (`src/Integrations`).

## Gestion Real

### Configuracion

En `.env` (ver `.env.example`):

| Variable | Para que |
|---|---|
| `GR_CUIT`, `GR_SECRET` | Credenciales de la API. Sin ellas la integracion queda apagada y el panel muestra la tarjeta gris. |
| `GR_CACHE_TTL` | Segundos que se reutiliza una ficha (por defecto 300). "Actualizar" en el panel siempre consulta. |
| `GR_AUTO_LINK` | `1` = si un cliente sin asociar escribe su DNI/CUIT, se asocia solo. `0` = solo se le sugiere al operador. |
| `GR_OS_GRUPO_ID` | Grupo de las ordenes de servicio. Sin este valor no se pueden crear ordenes desde el chat. |
| `GR_OS_TIPO`, `GR_OS_SUCURSAL` | Por defecto `CO` y `4`. |

Despues de copiar los archivos: `php bin/migrate.php` (aplica `003_gestion_real.sql`).

### Como funciona

- **Archivos**: `src/Integrations/GestionReal/GestionRealClient.php` (HTTP, autenticacion, actions),
  `src/Integrations/GestionRealAdapter.php` (normaliza datos para el panel + cache), `src/Services/CustomerService.php` (asociacion).
- **Autenticacion**: `Authorization: Basic base64(cuit:md5(cuit+secret+fecha))`, fecha `YYYY-MM-DD` de Buenos Aires.
  `contrato`, `conexiones`, `recibos`, `cmpoficiales`, `ordenesdeservicio` y `new_os` van sin `cuit`/`fecha` en el cuerpo.
- **Errores**: HTTP no 2xx => error con el status. JSON con `error` distinto de `0`/`"0"` => error con `descripcion` (o `status`).
  El operador ve el mensaje en el panel y queda en "Estado y errores".
- **Asociacion**: se guarda en `contacts` solo la referencia: `customer_ref` (= `idcustomer`), `customer_doc`, `customer_number`,
  nombre, quien y como se asocio. Los datos comerciales no se copian: se consultan a la API y se cachean en `gr_cache` (compartida entre servidores).
- **Origen de la asociacion**:
  - `operator`: el operador busco el DNI/CUIT y confirmo. Se considera verificada.
  - `whatsapp` / `ai`: el cliente escribio el documento. Queda marcada **no verificada** y el panel avisa
    "verifica su identidad antes de dar datos de la cuenta", con un boton "Confirmar identidad".
- **Que se consulta al abrir la ficha**: `cliente` (por documento), `contrato` (cada contrato, hasta 8) y `conexiones` (con `customer_number`).
  Pagos (`recibos`), comprobantes (`cmpoficiales`) y ordenes (`ordenesdeservicio`) se piden solo al abrir esa pestana.
- **Conexiones**: el formato interno de `radius`, `ochoquince`, `queues_secret` e `iptv` no esta documentado: se detectan IP, usuario y MAC
  por nombre de campo y el resto se muestra como "Detalle tecnico". **Todo campo con pass/secret/clave/token se descarta** y nunca llega al navegador.
- **Ordenes de servicio**: `createServiceOrder` no confia en una respuesta sin error. Solo informa la orden como creada si la API devuelve
  `orden_id`/`order_id`/`os_id`, o si al reconsultar `ordenesdeservicio` aparece una orden nueva en PEND/CONF. Si no, error y no se anota nada.
  Las creadas quedan como nota de sistema en la conversacion y en el historial de acciones.
- **Debito automatico**: `debautoConf()` y `debautoAdhesion()` estan implementados en el cliente, sin pantalla todavia.
  Los datos de tarjeta nunca se guardan en la base del chat.

### Vista del panel por departamento

Cada departamento tiene una vista (Administracion > Departamentos > "Panel: ..."):

| Vista | Que ve |
|---|---|
| Completa | Todo (como hasta ahora). Es la de operadores sin departamento. |
| Administracion | Cliente, saldo, facturas con PDF/cupon y botones de link de pago, pagos, comprobantes, contratos con plan y domicilio. Sin datos tecnicos de conexion. |
| Soporte | Cliente, contratos con domicilio y sus conexiones (IP, usuario, MAC, detalle tecnico) y ordenes de servicio. Sin importes, facturas ni links de pago: solo el aviso "tiene deuda, derivar a Administracion". |

- El recorte se hace en el servidor: lo que no corresponde no llega al navegador, y pagos/comprobantes devuelven 403 para Soporte.
- Admin y supervisores ven la completa y tienen "Ver como" en el panel para revisar las otras vistas.
- La migracion 004 asigna la vista inicial por nombre: departamentos con "soporte"/"tecnic" => Soporte; "administra"/"cobranza"/"factura" => Administracion.

### Endpoints internos (para la interfaz)

```
GET  api/conversations/{id}/customer[?refresh=1]
POST api/conversations/{id}/customer/search   {doc}
POST api/conversations/{id}/customer/link     {doc}
POST api/conversations/{id}/customer/unlink
GET  api/conversations/{id}/customer/payments | invoices | orders
POST api/conversations/{id}/customer/orders   {contrato_id, observaciones}
```

### Para confirmar con la API real

- `cliente_id` de `recibos`, `cmpoficiales` y `ordenesdeservicio`: se envia `idcustomer` (la documentacion solo aclara que `conexiones` usa `customer_number`).
- Formato de fechas de la API: se aceptan `YYYY-MM-DD...` y `DD/MM/YYYY`.
- Campo donde viene la IP en `radius`/`queues_secret` (se buscan campos con ip/addr/target/framed).

## IA (siguiente paso)

El punto de entrada ya existe: **`CustomerService::identify(int $conversationId, string $text, 'ai')`**.
Recibe el texto del cliente, busca un DNI/CUIT, lo consulta en Gestion Real y asocia el telefono. **No envia mensajes**: devuelve el
resultado para que la IA decida que contestar:

| status | Que hacer |
|---|---|
| `linked` | Asociado. `customer` trae nombre, estado, localidad. Saludar por el nombre y seguir. |
| `already_linked` | Ya estaba asociado. |
| `no_document` | El texto no trae documento: pedirlo ("¿Me pasas tu DNI o CUIT del titular?"). |
| `ambiguous` | Escribio mas de un numero: pedir cual es. |
| `not_found` | No existe en Gestion Real: pedir que lo revise o derivar a un operador. |
| `error` / `unavailable` | Problema con la API: derivar a un operador. |

Recomendacion: mientras la asociacion sea "no verificada", que la IA no revele datos sensibles de la cuenta (deuda, domicilio, IP) sin
una verificacion extra (por ejemplo, confirmar el domicilio o el nombre del titular). Cualquiera puede escribir un DNI ajeno.

Con la ficha (`GestionRealAdapter::profile($doc)`) la IA puede responder estado de cuenta, enviar el link de pago de Mercado Pago de la
factura impaga o crear una orden de servicio con `createServiceOrder()`.

## OLT Cloud (estado de la ONU, solo lectura)

### Configuracion

En `.env`: `OLT_USERNAME`, `OLT_PASSWORD` (sin ellos queda apagada), `OLT_URL` (vacia = `https://velonet.oltcloud.co`),
`OLT_CACHE_TTL` (60 s por defecto). Probar desde consola:

```bash
php bin/olt-test.php                 # token + /api/health
php bin/olt-test.php FHTT9857d5e0    # una ONU por serie
php bin/olt-test.php ZZZZ00000000    # serie inexistente: debe decir "no existe", no dar error
php bin/olt-test.php --alias "Nombre"
```

### Como funciona

- OLT Cloud no conoce clientes, conoce equipos. El vinculo lo da Gestion Real: de las conexiones de cada contrato se toma la
  serie de la ONU (campo `ONU`/`onu`, formato 4 letras + 8 hex, ej. FHTT9857d5e0).
- Se busca **por serie**. Si la serie no devuelve nada (equipo cambiado o no cargado) **se prueba el alias** antes de
  darla por sin datos. Si la conexion no tiene serie (fibra sin FTTH), se busca directamente por alias (`nombre`, si no el usuario).
- **Nombres que no coinciden exacto** (ej. en Gestion Real "Diaz Claudiia Beatriz Etiqueta Nro 3452640" y en OLT Cloud
  "Diaz Claudia Beatriz"): se prueban, en orden, el nombre de la conexion tal cual, el mismo sin "Etiqueta Nro ..." / "Nro ...",
  y el nombre del cliente en Gestion Real sin marcas en mayusculas al final ("DEBITO"). Por nombre **solo se acepta un resultado
  unico**: si hay varios equipos con ese nombre no se elige ninguno y se avisa. Si se encuentra por nombre se muestra la serie
  que tiene OLT Cloud con la nota "falta cargarla en Gestion Real".
- **Lecturas del modulo optico**: el listado (`/api/v2/ftth/equipment/list`) puede traer -99.99 aunque el equipo tenga medicion.
  Por eso, de cada equipo encontrado se pide el **detalle** (`GET /api/v2/ftth/equipment/{id}`, el id sale del listado), en
  paralelo: RX ONU, RX OLT, TX, temperatura, tension, corriente, distancia, ultima alarma, intermitencia y ultima caida.
  Si el detalle falla se usan los datos del listado. Para una sola ONU no hay endpoint que fuerce una medicion nueva
  (`update_signal` es por PON entero y asincrono), asi que se muestra lo que tiene el detalle.
- **Valores "sin lectura"**: OLT Cloud usa -99.99 dBm cuando no hay medicion (en su pantalla se ve "--"). Una potencia de
  -50 dBm o menos se toma como sin lectura y se muestra "—"; si no hay ninguna lectura de RX, TX 0 y 0 °C tambien.
  Sin lectura nunca hay falla de fibra. Si la ultima medicion tiene mas de un dia se aclara ("hace 3 dias").
- **"Sin datos" no es "sin servicio"**: si no hay datos del equipo se muestra "Sin datos del equipo (no indica falla de servicio)".
  Nunca se inventa un estado ni se pone Offline por defecto.
- **Falla de fibra** solo con datos de la ONU, equipo no apagado (ni Sem Energia ni Offline) y ademas estado LOS/loss o
  RX fuera de -27 a -8 dBm. Se muestra en rojo en la ONU y en el texto para la IA ("FALLA DE FIBRA CONFIRMADA").
- Cada conexion se muestra aunque no tenga serie (ONU "—"), con su nodo (`nodo`/`node`/`nas`). Los contratos sin conexion
  tecnica se ven igual, con su estado y plan.
- Token: `POST /api/token` -> `access` (Bearer). Se guarda en `gr_cache` (compartido entre servidores) hasta 60 s antes de su `exp`.
  Si una consulta da 401, se pide token nuevo y se reintenta una vez.
- Todas las ONU del cliente se consultan en paralelo; un 403 o una falla en una no afecta a las otras. Serie inexistente = "no figura".
- El estado de cada ONU se guarda `OLT_CACHE_TTL` segundos (1 minuto). "Actualizar" en el panel siempre consulta.
- `status` se compara exacto: `Online` verde; `Sem Energia` (se muestra "Sin energia") y `Offline` ambar; otro gris.
  Senal en dBm crudos (RX ONU, TX ONU, RX OLT), sin semaforo automatico: el criterio es del tecnico.
- La consulta va aparte de la ficha de Gestion Real (no la demora). Los seriales salen del servidor, no del navegador:
  no se puede consultar cualquier equipo. Administracion (vista billing) no recibe datos tecnicos.
- Endpoint: `GET api/conversations/{id}/customer/onu[?refresh=1]`.
- Implementados y sin uso hoy: `health()`; `onuByAlias()` se usa solo como respaldo.

### Para la IA

`CustomerService::techStatusText($conversationId)` devuelve texto plano listo para el contexto, una linea por conexion:
`- Conexion "Nombre" (802.1x / 815, IP 192.168.41.108) - contrato 313968 en 102 1817, General Pico: estado=Online, modelo=..., RX=-19.2 dBm, TX=2.1 dBm, OLT_RX=-21.4 dBm, temp=45°C, OLT=OLT-NORTE`.
Nunca lanza error: si algo falla devuelve una frase ("sin datos de ONU disponibles", "No se pudo consultar...").
