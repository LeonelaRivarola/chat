# Prueba de carga

Herramienta: `bin/stress-test.php` (PHP + curl, sin instalar nada).

## Forma rapida (un solo comando, en el servidor)

```bash
cd /var/www/chat && sudo -u www-data php bin/stress-test.php --auto https://URL-DEL-CHAT
```

Lee el token y la instancia del `.env`, crea un operador temporal, sube la carga por escalones (1, 2, 5, 10, 20, 40 msg/s,
1 minuto cada uno), espera que se procese todo, muestra el informe y la conclusion, y borra todo lo de la prueba
(tambien si se cancela con Ctrl+C). Opciones: `--steps 10,20,40,60`, `--seconds 30`, `--operators 8`.

Lo de abajo es la forma manual (lanzar desde otra maquina, varias instalaciones a la vez).

## Cuanto tiene que aguantar (4 ISP de ~2.000 abonados por servidor)

Cada ISP es una instalacion del chat (un numero de WhatsApp, su carpeta, su base, su `.env`). Por servidor: 4 instalaciones,
~8.000 abonados en total.

El peor caso realista es un **corte masivo**: muchos abonados escriben a la vez.

| Escenario | Cuenta | Mensajes entrantes/seg (total) |
|---|---|---|
| Dia normal | 5% de 8.000 escriben en 1 hora, 4 mensajes c/u | ~0,5 |
| Corte en un ISP | 30% de 2.000 en 15 minutos, 4 mensajes c/u | ~2,7 |
| Corte en los 4 ISP a la vez | 30% de 8.000 en 15 minutos, 4 mensajes c/u | ~10,7 |
| Pico dentro del corte (x3) | | **~32 (≈ 8 por instalacion)** |

Objetivo recomendado: que cada instalacion aguante **10 mensajes/seg** con todos los operadores conectados (margen sobre el pico).
Ademas, cada operador con el chat abierto hace ~0,7 consultas/seg (lista cada 4 s, conversacion cada 2,5 s).

## 1. Preparar `stress.json`

En la maquina desde donde se lanza la carga (mejor **otra** maquina: una PC o el otro servidor, para no robarle CPU al que se mide):

```json
{
  "targets": [
    {"name": "isp1", "url": "https://chat-isp1.tudominio.com", "webhook_token": "WEBHOOK_TOKEN de isp1", "instance": "EVOLUTION_INSTANCE de isp1",
     "operator_email": "un-operador@isp1", "operator_password": "su-clave"},
    {"name": "isp2", "url": "https://chat-isp2.tudominio.com", "webhook_token": "...", "instance": "...", "operator_email": "...", "operator_password": "..."},
    {"name": "isp3", "url": "https://chat-isp3.tudominio.com", "webhook_token": "...", "instance": "...", "operator_email": "...", "operator_password": "..."},
    {"name": "isp4", "url": "https://chat-isp4.tudominio.com", "webhook_token": "...", "instance": "...", "operator_email": "...", "operator_password": "..."}
  ],
  "steps": [1, 2, 5, 10, 20, 40],
  "step_seconds": 60,
  "operators_per_target": 8,
  "subscribers": 2000
}
```

- `steps`: mensajes entrantes por segundo **por instalacion**. Se prueba un escalon por vez y se corta en el primero que falla
  (con `--no-stop` sigue igual).
- `operators_per_target`: cuantos operadores simular con el chat abierto (pueden usar el mismo usuario).
- Opcional: `"limits": {"error_pct": 1, "webhook_p95_ms": 1000, "panel_p95_ms": 1500}`, `"verify_tls": false`, `"max_concurrency": 300`.
- Este archivo tiene tokens y claves: borralo al terminar.

## 2. Correr

```bash
php bin/stress-test.php --config stress.json
```

Ejemplo de salida:

```
msg/s c/u  msg/s tot  enviad.  errores  atras.   wh p50  wh p95  panel p95  panel/s  resultado
5          20         1200     0 0.0%   0        35 ms   120 ms  180 ms     22.4     OK
10         40         2400     0 0.0%   0        60 ms   410 ms  650 ms     22.4     OK
20         80         4800     37 0.8%  0        900 ms  2.3 s   3.1 s      21.9     NO AGUANTA
```

- **wh p95**: el 95% de los mensajes fue aceptado en menos de ese tiempo. Evolution reintenta si tarda mucho.
- **panel p95**: lo mismo para lo que ve el operador. Arriba de 1,5 s el chat "se siente lento".
- **atras.**: pedidos que no se pudieron ni mandar porque el servidor no respondia los anteriores.

## 3. Verificar en el servidor que se PROCESARON

Aceptar el webhook no alcanza: el mensaje se procesa despues. En el servidor, en cada instalacion:

```bash
cd /var/www/chat-isp1 && sudo -u www-data php bin/stress-test.php --report
```

Tiene que decir "Todos los eventos se procesaron" y una demora chica (segundos). Si quedan pendientes o la demora sube a
minutos, el servidor no da abasto aunque haya aceptado los mensajes.

## 4. Limpiar

```bash
sudo -u www-data php bin/stress-test.php --cleanup
```

Borra los contactos 54999... (con sus conversaciones y mensajes) y los eventos STRESS- de esa instalacion.

## Recomendaciones

- Hacela **fuera del horario de atencion**: la carga es real y afecta a los operadores conectados.
- Medi dos veces: primero contra la IP de **Tailscale** del servidor (mide solo el servidor) y despues contra el **dominio de
  Cloudflare** (incluye el tunel). Si la segunda da mucho peor, el cuello es el tunel o una regla de Cloudflare.
- Mientras corre, mira en el servidor `htop` (CPU, RAM) y la base de datos: el primero que llegue al limite es el cuello.
- Lo que la prueba **no** mide: envio de mensajes (para no mandar WhatsApp reales), descarga de fotos/audios desde Evolution
  y la carga del propio Evolution API. Si Evolution corre en el mismo servidor, comparte CPU con el chat.
- Si no aguanta: subir procesos de Apache/PHP-FPM (`pm.max_children`), habilitar OPcache, y revisar que la base de datos
  responda rapido (latencia a Oracle/TiDB).
