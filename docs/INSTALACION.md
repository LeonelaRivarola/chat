# Instalacion y actualizacion (Debian 12 + Apache + PHP 8.2)

Requisitos: PHP 8.1 o superior (Debian 12 trae 8.2), Apache 2.4, MySQL 8 / MariaDB 10.5+ (Oracle Cloud sirve), Evolution API v2 funcionando.

## 1. Paquetes (Servidor 1)

```bash
sudo apt update
sudo apt install -y apache2 php php-mysql php-curl php-mbstring unzip
sudo a2enmod rewrite headers
```

`fileinfo` y `pdo` vienen con PHP. Ajustar los limites de subida en `/etc/php/8.2/apache2/php.ini`:

```ini
upload_max_filesize = 16M
post_max_size = 20M
```

## 2. Copiar el sistema

```bash
sudo mkdir -p /var/www/chat-whatsapp
sudo unzip chat-whatsapp.zip -d /var/www/          # o copiar la carpeta
cd /var/www/chat-whatsapp
sudo cp .env.example .env
sudo nano .env                                     # completar (ver abajo)
sudo chown -R root:www-data .
sudo chmod 640 .env
sudo chmod -R g+w storage                          # storage/media y storage/logs deben poder escribirse
```

El **docroot de Apache es `public/`**. `src/`, `storage/`, `.env` y `database/` quedan fuera: nunca se sirven.

## 3. Base de datos

En MySQL (Oracle Cloud), con un usuario administrador:

```sql
CREATE DATABASE chat_whatsapp CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'chat'@'%' IDENTIFIED BY 'una-clave-larga';
GRANT ALL ON chat_whatsapp.* TO 'chat'@'%';
```

Restringir el origen del usuario a la IP del Servidor 1 y abrir el puerto 3306 solo para esa IP (regla de seguridad de Oracle Cloud). Si MySQL exige TLS, definir `DB_SSL_CA` en `.env`.

Las tablas del chat se crean en **su propia base**: no toca ninguna otra aplicacion que tengas en el mismo MySQL.

```bash
cd /var/www/chat-whatsapp
php bin/migrate.php                                # crea las tablas (001 a 004)
# Si cargaste el esquema a mano en TiDB (SQL de 001 y 002), no hace falta: ya quedaron registrados.
php bin/create-admin.php "Tu Nombre" vos@empresa.com   # pide la contrasena (min. 10 caracteres)
```

## 4. Apache (vhost con HTTPS)

`/etc/apache2/sites-available/chat.conf`:

```apache
<VirtualHost *:80>
    ServerName chat.tu-dominio.com
    DocumentRoot /var/www/chat-whatsapp/public

    <Directory /var/www/chat-whatsapp/public>
        AllowOverride All          # usa public/.htaccess
        Require all granted
    </Directory>
    # Si preferis AllowOverride None, copia aca las reglas de public/.htaccess:
    #   RewriteEngine On
    #   RewriteRule ^/api/(.*)$ /api.php?r=$1 [QSA,L]

    ErrorLog ${APACHE_LOG_DIR}/chat-error.log
    CustomLog ${APACHE_LOG_DIR}/chat-access.log combined
</VirtualHost>
```

```bash
sudo a2ensite chat && sudo systemctl reload apache2
sudo apt install -y certbot python3-certbot-apache && sudo certbot --apache -d chat.tu-dominio.com
```

HTTPS es obligatorio: las contrasenas y la sesion de los operadores viajan por ahi. Tailscale protege el trafico entre servidores, pero **no reemplaza** el login de la aplicacion.

## 5. Tarea programada (reintentos de webhooks)

```bash
sudo crontab -u www-data -e
```
```
* * * * * /usr/bin/php /var/www/chat-whatsapp/bin/process-events.php >> /var/www/chat-whatsapp/storage/logs/cron.log 2>&1
```

Reintenta eventos que fallaron (por ejemplo, descarga de un archivo mientras Evolution no respondia) y limpia datos viejos.

## 6. Conectar Evolution API

1. Evolution en Docker con **volumen persistente** para las instancias, asi la sesion de WhatsApp sobrevive a reinicios. Ejemplo en tu `docker-compose.yml`:
   ```yaml
   volumes:
     - evolution_instances:/evolution/instances
   ```
   Confirmar la ruta exacta de datos en la documentacion de tu version de imagen.
2. Crear la instancia (integracion Baileys) desde el Manager de Evolution. **No hace falta escanear el QR ahi**: se hace desde el chat (paso 5).
3. Completar `EVOLUTION_URL`, `EVOLUTION_APIKEY` y `EVOLUTION_INSTANCE` en `.env`.
4. Configurar el **webhook de la instancia** (desde el Manager o por la API de Evolution) con:
   - URL: `https://chat.tu-dominio.com/webhook.php?token=TU_WEBHOOK_TOKEN`
   - Eventos: `MESSAGES_UPSERT`, `MESSAGES_UPDATE`, `SEND_MESSAGE`, `CONNECTION_UPDATE`
   - "Webhook por eventos" desactivado (una sola URL) y "Webhook base64" **desactivado** (los archivos se descargan aparte).
   - Si Evolution corre en el Servidor 2 y el chat en el Servidor 1, puede usar la IP de Tailscale del Servidor 1 en lugar del dominio publico.
   El formato exacto de este paso depende de tu version: consultar `https://TU-EVOLUTION/docs` (Swagger) o la documentacion oficial.
5. **Vincular el telefono desde el chat** (solo administradores): clic en el indicador de WhatsApp de la esquina superior izquierda (o Administracion > Estado y errores > "Vincular / administrar WhatsApp").
   - *Escanear QR*: el QR se renueva solo y el asistente avisa cuando el telefono quedo conectado.
   - *Codigo de vinculacion*: se ingresa el numero y WhatsApp pide un codigo de 8 caracteres (WhatsApp > Dispositivos vinculados > Vincular con el numero de telefono).
   - Tambien permite reiniciar la conexion y desconectar el telefono. El navegador nunca ve la apikey de Evolution.
5. Entrar a `https://chat.tu-dominio.com`. El indicador de arriba a la izquierda debe decir **Conectado**.

## 7. Primeros pasos en el chat

Administracion (engranaje): crear operadores y supervisores, departamentos, etiquetas y respuestas rapidas (`/saludo`, con variables `{nombre}` y `{operador}`).


## Varios servidores web simultaneos (misma base de datos)

El sistema esta preparado para correr en 2 o mas servidores a la vez contra la misma base (por ejemplo TiDB):

- **Mismo codigo y mismo `.env` en todos**: misma base, mismo `WEBHOOK_TOKEN`, mismos datos de Evolution y `MEDIA_DRIVER=db`.
- **Sesiones de login** y **archivos recibidos/enviados** se guardan en la base (tablas `sessions` y `media_chunks`), no en el disco de cada servidor. Un operador puede ser atendido por cualquiera de los servidores sin perder la sesion.
- **Webhooks**: Evolution llama a una sola URL; cualquiera de los servidores puede recibirlo. Los eventos se guardan una sola vez y un unico proceso los atiende (reclamo atomico), asi que no hay mensajes duplicados.
- **Cron** (`process-events.php`): puede estar activo en los dos servidores sin problema.
- **Cloudflare Tunnel**: si los dos servidores ejecutan `cloudflared` con el mismo tunel, Cloudflare reparte el trafico entre ambos. Funciona gracias a lo anterior.
- **Actualizar**: copiar los archivos nuevos en **todos** los servidores, y ejecutar `php bin/migrate.php` **una sola vez** (en cualquiera). Conservar el `.env` de cada uno.
- El tamano de subida de `php.ini` (`upload_max_filesize`, `post_max_size`) debe configurarse en cada servidor.

## Actualizar

```bash
cd /var/www/chat-whatsapp
sudo cp -a . /var/backups/chat-whatsapp-$(date +%F)   # respaldo del codigo
# mysqldump de la base antes de cada actualizacion:
mysqldump -h HOST -u chat -p chat_whatsapp > /var/backups/chat-$(date +%F).sql
# reemplazar archivos nuevos (conservando .env y storage/) y luego:
php bin/migrate.php                                    # aplica solo las migraciones nuevas
sudo systemctl reload apache2
```

## Respaldos

- Base de datos: `mysqldump` diario.
- Archivos recibidos/enviados: con `MEDIA_DRIVER=db` ya van dentro de la base. Solo con `MEDIA_DRIVER=local` hay que copiar `storage/media/`.

## Problemas comunes

| Sintoma | Revisar |
|---|---|
| "Sin respuesta" en el indicador de WhatsApp | `EVOLUTION_URL` alcanzable desde el Servidor 1 (`curl -H "apikey: ..." URL/instance/connectionState/INSTANCIA`) |
| Llegan mensajes pero no se ven | Administracion > Estado y errores; `storage/logs/php-error.log` |
| Webhook devuelve 401 | El token de la URL no coincide con `WEBHOOK_TOKEN` |
| No se guardan archivos | Limites de `php.ini` (`upload_max_filesize`) y permisos de `storage/logs` |
| Te desloguea al cambiar de servidor | Falta aplicar la migracion 002 (tabla `sessions`) o los servidores usan bases distintas |
| `/api/...` da 404 | `a2enmod rewrite` y `AllowOverride All` en el vhost |
