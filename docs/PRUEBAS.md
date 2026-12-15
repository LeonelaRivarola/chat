# Pruebas

## Lo que ya esta probado automaticamente (100 comprobaciones)

`tests/run.sh` levanta **dos instancias de la aplicacion** (simulan dos servidores web sobre la misma base) y un **Evolution SIMULADO** (`tests/fake_evolution.php`) y ejecuta `tests/e2e.php`.
Para correrlas: crear una base de prueba, copiar `tests/test.env.example` a `.env` y ejecutar `./tests/run.sh`.
**Atencion: borra los datos de la base configurada.**

Cubre: login y bloqueo por intentos, CSRF, permisos por rol, webhook (token, duplicados, grupos, otra instancia),
creacion de contactos/conversaciones, union de formatos de telefono (549... y 54...), descarga y servicio protegido de archivos,
envio de texto/imagen/respuesta citada, estados enviado/entregado/leido sin retroceder, fallos y reintento manual,
notas internas que nunca llegan a WhatsApp, conflicto entre operadores (409) y toma de conversacion, resolver/reabrir,
etiquetas, respuestas rapidas, rechazo de archivos peligrosos, busqueda a prueba de inyeccion SQL,
carrera "webhook antes que la respuesta HTTP", reintento de eventos pendientes,
sesion y token CSRF compartidos entre dos servidores, cierre de sesion global, archivo recibido por un servidor y mostrado por el otro,
el mismo webhook llegando a los dos servidores a la vez (un solo mensaje), reclamo de eventos, archivos de varios MB y Range entre trozos, IP real tras Cloudflare.

## Lo que NO esta probado: requiere tu Evolution real

El simulador sigue la documentacion, pero **solo una instancia real puede confirmar** estos puntos.
Marcar cada uno al probar (todo el payload crudo queda guardado en la tabla `webhook_events` para diagnosticar):

- [ ] Llega un mensaje de texto de un cliente y aparece en el chat (confirma nombres de evento y estructura `data.key` / `data.message`).
- [ ] Si algun contacto llega como `@lid` sin numero real: queda registrado en Estado y errores como "no se pudo obtener un telefono valido". Avisar para ajustar el parser.
- [ ] El mensaje enviado desde el chat llega al celular del cliente.
- [ ] Imagen entrante: se descarga y se ve (confirma `chat/getBase64FromMediaMessage`).
- [ ] Documento, audio y video entrantes se descargan.
- [ ] Imagen / PDF / video enviados desde el chat llegan con su leyenda (confirma `sendMedia`; el adaptador manda `fileName` y `filename` por un problema conocido de algunas versiones).
- [ ] **Audio enviado** desde el chat llega como audio/nota de voz (endpoint `sendWhatsAppAudio`; el formato mas compatible con WhatsApp es OGG/Opus).
- [ ] Los estados de entrega y lectura (tildes) se actualizan (confirma `MESSAGES_UPDATE`).
- [ ] **Vincular desde el chat**: el QR aparece, se renueva y al escanearlo el asistente pasa a "conectado" (confirma `GET /instance/connect/{instancia}`).
- [ ] **Codigo de vinculacion** con el numero llega como 8 caracteres (confirma el parametro `number` de `connect`; si tu version no lo devuelve, el asistente lo avisa).
- [ ] **Desconectar** y **Reiniciar conexion** funcionan (confirma `DELETE /instance/logout` y `POST|PUT /instance/restart`).
- [ ] El numero y nombre del perfil conectado se muestran (confirma `GET /instance/fetchInstances?instanceName=`).
- [ ] Responder a un mensaje especifico se ve citado en el celular.
- [ ] Mensaje escrito desde el celular de la empresa aparece en el chat como saliente.
- [ ] Reiniciar el contenedor de Evolution: la sesion persiste y el indicador vuelve a "Conectado".
- [ ] Desconectar WhatsApp: el indicador pasa a "Desconectado".

## Prueba con varios operadores (manual)

- [ ] Con los 2 servidores y Cloudflare Tunnel: iniciar sesion y navegar varios minutos sin que te pida login de nuevo; una imagen recibida se ve siempre.
- [ ] Dos operadores abren la misma conversacion: aparece el aviso "X esta viendo esta conversacion".
- [ ] Operador B intenta responder una conversacion de A: pide confirmacion y deja registro de la transferencia.
- [ ] Supervisor reasigna sin restricciones.

## Gestion Real con la API real (manual)

Primero desde consola, sin tocar el chat (usa el `.env`):

```bash
php -r 'require "src/bootstrap.php"; print_r(Chat\Integrations\GestionReal\GestionRealClient::fromConfig()->cliente("DNI_DE_PRUEBA"));'
```

- [ ] Responde con el cliente (si da "HTTP 401" revisar GR_CUIT/GR_SECRET y la hora del servidor: la fecha de la firma es la de Buenos Aires).
- [ ] En el chat, "Identificar cliente" con un DNI y con un CUIT: muestra nombre, estado y localidad correctos.
- [ ] Asociar: aparecen deuda, facturas impagas, contratos con plan y las conexiones con IP y usuario correctos.
- [ ] El link "Enviar link de pago" abre el pago de Mercado Pago de esa factura; PDF y cupon abren.
- [ ] Pagos, Comprobantes y Ordenes coinciden con lo que ves en Gestion Real (confirma que `cliente_id` = idcustomer es correcto).
- [ ] Crear una orden de prueba: aparece en Gestion Real en PEND con el contrato y las observaciones correctos.
- [ ] Con `GR_AUTO_LINK=1`, escribir el DNI desde otro telefono: la conversacion se asocia sola con el aviso "no verificado".

## Si algo no coincide

Administracion > Estado y errores muestra los errores recientes. En la base:
`SELECT id, event, status, error, payload FROM webhook_events ORDER BY id DESC LIMIT 20;`
Pasame un payload real (sin datos sensibles) y ajusto `src/Integrations/EvolutionParser.php`.
