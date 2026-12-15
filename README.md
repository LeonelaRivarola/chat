# Chat de atencion por WhatsApp (Evolution API)

Interfaz web de tres columnas para atender clientes por WhatsApp con varios operadores: conversaciones, chat y ficha del cliente.
PHP 8.1+ sin dependencias, MySQL, Apache. Independiente de TrackISP.

## Que hace hoy (funcional)

- Recibe mensajes de WhatsApp por webhook de Evolution API y los muestra en pantalla casi en tiempo real (cada ~2,5 s).
- Envia texto, imagenes, documentos, audios y videos; responde citando un mensaje; muestra estados enviado/entregado/leido; reintenta los fallidos.
- Recibe y descarga imagenes, documentos, audios, videos y stickers.
- Conversaciones con estados (abierta / pendiente / resuelta), asignacion, transferencia, departamentos, etiquetas, no leidos y filtros (todas, nuevas, abiertas, pendientes, resueltas, mias, sin asignar, por operador / departamento / etiqueta) con busqueda por nombre, telefono o nro. de cliente.
- Notas internas (guardadas aparte: nunca se envian a WhatsApp), respuestas rapidas con `/atajo` y variables.
- Varios operadores con roles (administrador, supervisor, operador), aviso de "X esta viendo esta conversacion" y confirmacion antes de pisar una conversacion ajena.
- **Gestion Real**: el telefono se asocia a un cliente por DNI/CUIT (el operador lo busca, o se asocia solo cuando el cliente lo escribe si `GR_AUTO_LINK=1`).
  El panel derecho muestra estado del cliente, deuda y facturas impagas (con PDF, cupon y boton para enviar el link de pago de Mercado Pago),
  contratos con plan y estado, conexiones (IP, usuario, MAC), pagos, comprobantes y ordenes de servicio; permite crear ordenes verificadas.
  Lo que se ve depende del departamento: Administracion (saldo y links de pago), Soporte (contratos, domicilios y conexiones) o Completa.
- Panel de administracion, historial de acciones, registro de errores.
- Asistente para **vincular el telefono desde el chat** (administradores): QR que se renueva solo con cuenta regresiva, alternativa por codigo de vinculacion, aviso al conectarse, y botones para reiniciar o desconectar.

## Reportes

Administracion > Reportes (supervisores y administradores): mensajes recibidos y enviados (operadores / IA), atenciones
(cada vez que un cliente escribe cuenta como una atencion, aunque sea el mismo numero), cuantas resolvio la IA, cuantas
derivo y a que area, tiempos de primera respuesta, detalle por dia y por operador, y descarga en CSV para Excel.
Despues de instalar, `php bin/backfill-episodes.php` estima las atenciones anteriores a partir del historial.

## Asistente con IA

Responde solo por WhatsApp con Cerebras (gpt-oss-120b): pide el DNI, verifica al titular, consulta Gestion Real y OLT Cloud,
asocia el telefono al cliente y deriva a una persona cuando hace falta. Base de conocimiento editable en Administracion > IA.
Instalacion y funcionamiento: docs/IA.md.

## Varios servidores

Puede correr en varios servidores web a la vez contra la misma base (sesiones y archivos viven en la base; ver `docs/INSTALACION.md`).

## Seguridad

Login con bloqueo por intentos, contrasenas con hash, sesiones HttpOnly/SameSite, proteccion CSRF, consultas parametrizadas (SQL injection),
contenido siempre escapado (XSS) y CSP estricta, archivos fuera del docroot servidos solo con sesion, validacion del tipo real de archivo,
webhook con token secreto, eventos idempotentes (sin duplicados) con reintentos, credenciales solo en `.env` del servidor.

## Estructura

```
public/            unico directorio expuesto por Apache (index, login, api, webhook, assets)
src/Core           config, base de datos, autenticacion, utilidades
src/Services       ChatService (logica del chat), CustomerService (asociacion con Gestion Real), MediaStore (archivos)
src/Integrations   EvolutionAdapter + EvolutionParser, GestionReal/ (cliente HTTP) + GestionRealAdapter, OltCloud/ (cliente HTTP) + OLTCloudAdapter, contrato CustomerProvider
database/migrations  esquema SQL
bin/               migrate.php, create-admin.php, process-events.php (cron)
storage/           logs (y archivos si MEDIA_DRIVER=local)
tests/             pruebas automaticas con Evolution simulado
docs/              INSTALACION, PRUEBAS, INTEGRACIONES
```

## Pendiente

- **OLT Cloud**: estado de la ONU de cada conexion (Online/Sin energia/Offline, modelo, RX/TX, RX en la OLT, temperatura, OLT) en el panel de Soporte. Probar con `php bin/olt-test.php SERIE`.

Prueba de carga: `docs/PRUEBA-DE-CARGA.md` (`php bin/stress-test.php`).

IA: estructura lista, ver `docs/INTEGRACIONES.md` (identificacion de clientes y resumen tecnico en texto).
Antes de usarlo en produccion, completar la lista de `docs/PRUEBAS.md` con tu Evolution real.

## Limitaciones conocidas

- Tiempo real por consultas periodicas (no WebSocket): suficiente para decenas de operadores, simple de operar en Apache.
- Sin grupos de WhatsApp (se ignoran) ni grabacion de audio desde el navegador (se adjuntan archivos de audio).
- Todos los operadores ven todas las conversaciones (no hay visibilidad restringida por departamento).
