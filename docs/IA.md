# Asistente con IA

La IA atiende por WhatsApp las conversaciones que no tiene ningun operador. Usa **Cerebras** con el modelo
**gpt-oss-120b** (sirve cualquier proveedor compatible con la API de OpenAI, cambiando `AI_BASE_URL` y `AI_MODEL`).

## Que hace

- Responde consultas generales con la **base de conocimiento**: planes, precios, horarios, medios de pago, etc.
- Ante "no tengo internet" y consultas de cuenta:
  1. Pide el **DNI o CUIT del titular** y lo busca en Gestion Real.
  2. Con el documento alcanza: **asocia el telefono al cliente** y confirma el titular con una pregunta corta
     ("¿El servicio esta a nombre de Contreras Paola, verdad?"). Si el cliente dice que no, quita la asociacion
     y le pide que revise el numero. La proxima vez que escriba ya lo reconoce y no le vuelve a pedir el DNI.
  3. En la nota interna queda si el telefono coincidia con el registrado o si fue solo por el documento informado.
  4. Consulta el **estado del servicio**: conexion activa o bloqueada, plan, estado y señal de la ONU en OLT Cloud.
     - Si la conexion esta bloqueada, consulta la cuenta y envia el link para pagar el saldo total.
     - Sigue el procedimiento de soporte de la base de conocimiento. Los documentos son procedimientos obligatorios: tienen prioridad sobre las pautas generales de la IA.
     - Con falla de fibra puede crear la **orden de servicio** en Gestion Real (grupo `GR_OS_GRUPO_ID` del .env). El sistema vuelve a consultar
       el estado real antes de crearla: sin falla de fibra no la crea. Tampoco crea mas de una por conversacion cada 24 horas.
     - Los datos de la ONU (estado, potencias, IP) son internos: no se los cuenta al cliente.
- **Deriva a una persona** si el cliente lo pide, si no puede resolver, o si se trata de altas, bajas, cambios de plan o visitas.
  - La conversacion pasa al departamento configurado y queda "no leida".
  - Se agrega una nota interna con el resumen para el operador.
- No comparte datos internos: IP, numero de serie, potencias, nodo.

## Cortes masivos (grupo interno de soporte)

1. Agregar el numero de WhatsApp del chat al grupo donde el equipo avisa los cortes.
2. En Evolution, la opcion **Ignorar grupos** (`groupsIgnore`) tiene que estar **desactivada**. Si no, los mensajes de grupos nunca llegan.
3. En **Administracion > Cortes**, elegir el grupo y guardar.

Desde ese momento, la IA lee cada mensaje del grupo. Nunca escribe en el grupo y esos mensajes no aparecen como chats.

- "vamos a trabajar en calle 5 esq 108": abre un corte, con la zona normalizada segun el documento de direcciones de la base de conocimiento.
- "listo", respondiendo al aviso: cierra ese corte. No consulta a la IA.
- "listo" sin responder a ningun mensaje: si hay un solo corte activo, lo cierra; si hay varios, queda marcado "no se entendio" para revisarlo a mano.
- Avisos sin corte (por ejemplo "no se esperan cortes"), saludos y coordinacion interna: se ignoran.
- Un corte que nadie cerro se da por terminado a las 24 horas (`AI_OUTAGE_MAX_HOURS`).

En el panel se ven los cortes activos, los resueltos y como se interpreto cada mensaje del grupo. Ahi se pueden cargar, editar, cerrar, reabrir o borrar cortes a mano.

En la atencion, la IA recibe los cortes activos y los compara con el domicilio del contrato del cliente.
Que decirle al cliente cuando esta en zona de corte se define en la base de conocimiento.
Por ejemplo, en un documento "Cortes masivos": "Si el domicilio del cliente esta en la zona de un corte activo, decile que hay un trabajo en su zona, que el servicio vuelve cuando terminen y no generes orden de servicio".

## Varias empresas en Gestion Real

Con `GR2_CUIT` y `GR2_SECRET` en `.env` (misma URL, otro CUIT y secret), cada DNI se busca en las dos empresas al mismo tiempo:

- Si esta en una sola, se trabaja con esa (el panel muestra la empresa).
- Si esta en las dos, se junta todo en una sola ficha: contratos de ambas (marcados con su empresa), una cuenta por empresa con su deuda y su link de pago, y el historial de pagos, comprobantes y ordenes de las dos.
- Los contratos de la segunda empresa se identifican como `2:NUMERO` (por ejemplo `2:310625`), asi no se confunden numeros iguales de empresas distintas.
- Las ordenes de servicio se crean en la empresa del contrato, con su grupo (`GR_OS_GRUPO_ID` o `GR2_OS_GRUPO_ID`).
- OLT Cloud es uno solo para las dos.

## Consumo de la base de datos

TiDB Cloud cobra por consulta (Request Units). Para gastar poco:

- El servicio de la IA no consulta la base cada segundo. Cuando entra un mensaje, el webhook deja un aviso local (`storage/ai-wake`) y el servicio lo ve en menos de 1 segundo. Sin avisos, revisa la base cada `AI_IDLE_CHECK_SECONDS` (15 s) con una sola consulta liviana, por si algun aviso se perdio.
- La configuracion, el mantenimiento de cortes y el "latido" del servicio se hacen una vez por minuto (guardar en Administracion > IA avisa al servicio para que relea la configuracion enseguida).
- La pantalla de cada operador pregunta cada 3 s "¿cambio algo?" (`api/sync`, una consulta con indices) y recarga la lista o la conversacion abierta solo si hubo cambios; cada 60 s recarga igual. Con la pestaña oculta no consulta.
- `storage/` tiene que ser escribible por www-data (el webhook escribe el aviso ahi).

## Horario de atencion

En **Administracion > IA > Horario de atencion** se cargan los dias y horarios en que hay personas atendiendo (hasta dos franjas por dia), los dias cerrados (feriados) y el mensaje para fuera de horario.

- La IA responde las 24 horas. El horario solo define cuando hay personas.
- Si la IA deriva fuera de horario, el cliente recibe el mensaje configurado (lo decide el sistema, no la IA). `{proximo}` se reemplaza por la proxima apertura: "hoy a las 16:00", "mañana a las 08:00", "el lunes a las 08:00".
- Tambien se usa cuando la IA no puede responder (error o limite de respuestas por hora).
- La conversacion queda derivada en el departamento, igual que en horario, para que la respondan al volver.
- La IA conoce el horario y si en este momento hay personas: puede contestarle al cliente cuando lo atienden.

## Quien atiende cada conversacion

| Situacion | Responde |
|---|---|
| Conversacion nueva o sin operador asignado | IA |
| Un operador responde o la toma | Operador; la IA queda en pausa en esa conversacion |
| La IA deriva | Operador (departamento del area) |
| Boton **Devolver a la IA** en la cabecera | IA; la conversacion queda sin asignar |
| Conversacion resuelta y el cliente vuelve a escribir | IA, de nuevo |

En la lista, las conversaciones que esta atendiendo la IA llevan la etiqueta **🤖 IA**. Sus mensajes aparecen como "Asistente IA".

## Instalacion (en cada servidor)

1. Actualizar la base de datos (crea las tablas y columnas de la IA):

   ```bash
   cd /var/www/chat && sudo -u www-data php bin/migrate.php
   ```

2. En el `.env`, poner la clave de Cerebras. El resto de los valores tiene un default (ver `.env.example`).

   ```
   AI_API_KEY=csk-...
   ```

3. Instalar el **servicio de respuestas**, uno por instalacion. Responde en 3 a 5 segundos.
   Crear el archivo `/etc/systemd/system/chat-ia@.service`:

   ```ini
   [Unit]
   Description=IA del chat (%i)
   Wants=network-online.target
   After=network-online.target

   [Service]
   User=www-data
   ExecStart=/usr/bin/php /var/www/%i/bin/ai-worker.php
   Restart=always
   RestartSec=3

   [Install]
   WantedBy=multi-user.target
   ```

   Activarlo, con el nombre de la carpeta de la instalacion. Para `/var/www/chat`:

   ```bash
   systemctl daemon-reload
   systemctl enable --now chat-ia@chat
   systemctl status chat-ia@chat
   ```

   Con varias instalaciones (un ISP por carpeta), se activa uno por cada una: `chat-ia@isp2`, `chat-ia@isp3`, etc.
   - Puede correr en los dos servidores a la vez: cada conversacion la responde uno solo.
   - Si el servicio no esta corriendo, el cron (`bin/process-events.php`) responde igual, pero con hasta 1 minuto de demora.

4. (Opcional) Para cargar documentos PDF: `apt install poppler-utils`. Los .docx necesitan `php-zip`.

5. En el chat, ir a **Administracion > IA** y seguir estos pasos:
   - cargar la base de conocimiento;
   - probarla en **Probar la IA**;
   - elegir los departamentos para las derivaciones;
   - marcar **Responder con IA** y guardar.

## Base de conocimiento: consejos

- Un documento por tema: "Planes y precios", "Horarios y oficinas", "Medios de pago", "Problemas comunes de conexion", "Cobertura".
- Texto concreto y actualizado. La IA no inventa: si algo no esta, deriva a una persona.
- Desactivar un documento lo saca de las respuestas sin borrarlo. Sirve para promociones vencidas.
- Si los documentos activos suman menos de 15.000 caracteres, la IA los lee completos en cada respuesta. Si suman mas, busca los fragmentos relevantes.
- **Instrucciones de la empresa**: reglas de tono y comportamiento. Por ejemplo, "no ofrecemos television", o "firmar como Vero".

## Consumo y limites

- En Administracion > IA se ven las respuestas y los tokens de las ultimas 24 horas y de los ultimos 30 dias, y el ultimo error.
- Tope por conversacion: `AI_MAX_REPLIES_PER_HOUR` (20). Al superarlo, la IA deriva a una persona. Evita bucles y abusos.
- Si Cerebras no responde (clave invalida, limite de uso, caida), la IA reintenta una vez. Si sigue fallando, avisa al cliente que lo atiende una persona y deriva.
- La prueba de carga (numeros 54999...) nunca se responde con IA.
