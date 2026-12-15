# Base de conocimiento: direcciones en General Pico y zona (La Pampa)

Documento de referencia para interpretar, comparar y normalizar domicilios — útil para **cortes** (planificación por zona), validación con el cliente y cruce con sistemas de gestión (p. ej. campo `domicilio` + `localidad` en contratos).

**Ámbito principal:** ciudad de **General Pico**, departamento Maracó, provincia de La Pampa.  
**Código postal (CPA base):** **L6360** / **6360** (localidad General Pico).

---

## 1. Idea general

General Pico tiene un **emplazamiento en cuadrícula** muy marcado: la mayoría de los domicilios urbanos se expresan con **dos números de calle** (o una calle numerada + altura) y, a menudo, referencias **entre** calles o **esquina** con otra calle.

Fuera del trazado regular aparecen:

- **Calles y avenidas con nombre propio** (comerciales, diagonales, circunvalación).
- **Barrios** con nomenclatura propia o extensiones **Norte** / **bis**.
- **Zona rural** del partido: **rutas**, **kilómetros**, campos y localidades cercanas (no siempre “General Pico” como localidad).

No asumir que todo domicilio sigue el mismo patrón: primero clasificar **urbano numerado**, **urbano con nombre**, **barrio**, o **rural**.

---

## 2. Formato urbano más frecuente (calles numeradas)

### 2.1 Estructura habitual

Patrones que aparecen en operación y en gestión de abonados:

| Patrón | Ejemplo |
|--------|---------|
| Calle + Nro + altura | `Calle 15 Nro 1234` |
| Calle + altura (sin “Nro”) | `Calle 9 100` |
| Calle + Nro + esquina | `Calle 7 Nro 315 esq 2` |
| Solo números (estilo hablado/catastro) | `102 1817` → calle **102**, altura **1817** |
| Entre calles | `Calle 17 entre 24 y 26` |
| Variante corta “entre” | `13 Entre 118 y 120`, `12 Entre 109 y 111 Número 850` |

**Lectura recomendada:**

1. Identificar la **calle principal** (la que lleva la **altura** / número de puerta).
2. La **altura** es el número después de `Nro`, `N°`, `Numero` o el segundo grupo numérico en formas abreviadas.
3. `esq`, `esquina`, `equina` (error frecuente) → otra **calle de referencia**, no altura.
4. `entre X y Y` → referencia de ubicación; la altura puede ir aparte o al final.

### 2.2 Calles “bis”

Existen calles con sufijo **Bis** (ej. `Calle 13 Bis`, `450 Bis`, `221 Bis`, `Calle 407 Bis Nro. …`).

- **Bis no es intercambiable** con la calle sin bis: tratarlas como vías distintas para cortes y georreferencia.
- Puede haber **ambas** en la misma zona (`13` y `13 Bis`).

### 2.3 Cuadrícula histórica (contexto, no obligatorio para cortes)

El ejido urbano histórico se organizó en manzanas dentro de un marco de calles numeradas (referencia histórica aproximada: entorno entre calles **1**, **2**, **32**, **33** y extensiones). Para cortes operativos suele alcanzar con **calle + altura** y, si aplica, **barrio**; la numeración de manzana/lote rara vez viene en consultas de clientes.

---

## 3. Calles con nombre y avenidas

No todo es “Calle N”. También aparecen, entre otras:

- **Belgrano**, **Tiscornia**, **Torres Cerviño** / diagonal Torres Cerviño
- **Boulevard** (ej. Boulevares históricos, **Avenida de Circunvalación** con altura)
- **San Martín** y otras avenidas típicas de ciudades pampeanas (en clientes de otras localidades del interior suelen usarse igual)

Formato típico: `Av. San Martin 100`, `Tiscornia 450`, `Avenida de Circunvalacion Nro. 1200`.

**Regla:** conservar el **nombre completo** normalizado; no convertir una avenida nombrada a “Calle N” sin dato confirmado.

---

## 4. Barrios

General Pico incluye muchos barrios (nombres pueden figurar en dirección, en referencia del cliente o solo en conversación). Ejemplos frecuentes en mapas y callejeros:

- Centro, Norte, Este, Roca, Don Bosco, La Loma, Malvinas, Pueblo Nuevo, Parque Industrial (Este/Oeste), Zona Franca, Energía y Progreso, Indios Ranqueles, y otros.

**Uso en cortes:**

- Un barrio **ayuda a desambiguar** pero **no reemplaza** calle y altura si el servicio está en zona urbana numerada.
- En barrios periféricos puede aparecer nomenclatura **Norte** en calles (`Calle 26 Norte`, `Calle 30 bis Norte`, etc.) — tratar **Norte** como parte del nombre de vía.

Si el cliente solo dice el barrio (“soy de Don Bosco”) **no** inferir calle ni manzana: pedir **calle y número** o contrastar con el domicilio del contrato.

---

## 5. Localidad y campo `localidad`

En sistemas de gestión suele venir:

- **`domicilio`:** texto de la vía (calle, número, referencias).
- **`localidad`:** casi siempre `General Pico` para servicios en ciudad; en zona rural puede ser otra localidad del partido (ej. **Dorila**, u otras).

**Reglas:**

- Mismo texto de calle con `localidad` distinta → **no** asumir mismo punto geográfico.
- Cliente dice “General Pico” pero el contrato dice otra localidad con **Ruta … km …** → priorizar el **contrato** para el corte técnico.

---

## 6. Zona rural, rutas y partido

Patrones habituales fuera del cordón urbano denso:

| Patrón | Ejemplo |
|--------|---------|
| Ruta + km | `Ruta 1 km 5` |
| Ruta provincial/nacional + referencia | `RN 35 km 12`, `RP 1 km 5` (normalizar prefijos) |
| Establecimiento / campo | `Estancia …`, `Campo …`, `Paraje …` |
| Acceso secundario | `Camino vecinal …`, `Sendero …` |

Para **cortes**:

- Agrupar por **tramo de ruta + km** o por **localidad** según cómo planifiquen cuadrillas.
- Kilómetros mal escritos (`km5`, `km 05`, `Kilometro 5`) unificar a forma `km N`.

Localidades del entorno (no exhaustivo): **Dorila**, **Speluzzi**, **Anguil** (otro departamento, pero clientes a veces mezclan referencias), y parajes rurales del departamento Maracó. Confirmar siempre con `localidad` del contrato.

---

## 7. Abreviaturas y errores frecuentes (WhatsApp / voz)

Normalizar al leer o comparar:

| Entrada del cliente | Interpretación |
|---------------------|----------------|
| `esq`, `esquina`, `equina`, `equi` | esquina con otra calle |
| `e/`, `entre`, `ent` | entre calles |
| `Nro`, `N°`, `nro`, `#`, `numero`, `NUMERO` | número de puerta |
| `C/`, `C`, `calle` (minúscula) | Calle |
| `Av`, `Av.`, `avenida` | Avenida |
| `B°`, `barrio`, `Bo` | barrio (contexto) |
| `y` entre dos números (`7 y 2`) | a veces **esquina** calle 7 con calle 2, no “entre” |
| Faltan palabras (`104 1200`) | suele ser **calle 104, altura 1200** |
| `Calle 36 enntre 7 y` (typos) | reconstruir intención: entre 7 y … (falta dato) |

**Tildes y mayúsculas:** no usar para decidir coincidencia (`NUMERO` = `Número`).  
**Espacios extra, comas y puntos:** ignorar para comparación flexible.

---

## 8. Normalización sugerida (para comparar domicilios)

Objetivo: saber si dos textos **probablemente** son el mismo punto (cortes, verificación de identidad).

1. Pasar a minúsculas ASCII donde sea seguro; unificar `n°` → `nro`.
2. Expandir abreviaturas estándar: `av` → `avenida`, `blvd` → `boulevard`, `esq` → `esquina` (o quitar y guardar calle de esquina como metadata).
3. Eliminar prefijos redundantes: `calle calle 7` → `calle 7`.
4. Extraer tripleta cuando se pueda:
   - `via_principal` (ej. `calle 7`, `calle 7 bis`, `av san martin`)
   - `altura` (número de puerta)
   - `referencia` (`entre 24 y 26`, `esquina 2`)
5. **Bis** y **Norte** forman parte de `via_principal`.
6. Si solo hay dos números grandes (`102 1817`): asumir **primero = calle, segundo = altura** solo si encaja en patrón urbano de Pico; si hay duda, marcar **ambiguo** y no agrupar corte automático.

Forma canónica opcional para almacenar comparaciones:

```text
calle {N} nro {altura} [, esquina {M}] [, entre {A} y {B}] | localidad General Pico
```

Ejemplos canónicos:

- `Calle 7 Nro 315 esq 2` → `calle 7 nro 315 esquina 2, localidad general pico`
- `Calle 9 100` → `calle 9 nro 100, localidad general pico`
- `102 1817` → `calle 102 nro 1817, localidad general pico` (verificar con contrato)

---

## 9. Coincidencia con mensaje del cliente vs. contrato

Para **cortes** y verificación:

| Situación | Acción |
|-----------|--------|
| Misma calle y altura, distinto orden de palabras | Considerar **match** |
| Misma calle, distinta altura | **No match** — otro punto |
| Calle vs. bis distinta | **No match** |
| Urbano en contrato, cliente da solo barrio | Pedir calle y número |
| Rural en contrato, cliente da dirección urbana | **Alerta** — posible error de contrato o mudanza |
| Solo “esquina” sin altura | Insuficiente para corte fino; usar referencia o confirmar |

La verificación de identidad en atención al cliente puede usar domicilio parcial (calle correcta, altura aproximada); para **orden de corte en campo** debe coincidir el domicilio de **servicio** del contrato afectado.

---

## 10. Ejemplos (válidos / inválidos para automatizar)

### Buenos para parseo

- `Calle 15 Nro 1234, General Pico`
- `Calle 7 Nro 315 esq 2`
- `Calle 17 entre 24 y 26`
- `Calle 13 Bis 975 Entre 118 y 120`
- `Avenida de Circunvalacion Nro. 2100`
- `Ruta 1 km 5, Dorila`

### Ambiguos (no cortar solo por texto)

- `Don Bosco, cerca de la plaza`
- `Calle 10` (sin altura)
- `frente al corralón`
- `7 y 2` (confirmar esquina vs. otro significado)

### Inválidos como única fuente

- `General Pico` sin calle
- `La Pampa`
- `mi casa, pasando el semáforo`

---

## 11. Agrupación orientativa para cortes urbanos

Sin mapa GIS, una heurística operativa (ajustar según red real):

1. **Por calle principal** de la cuadrícula (ej. cortes que afectan tramo de **Calle 105** entre **2** y **4**).
2. **Por barrio** cuando el aviso es masivo y la red está etiquetada por barrio en NOC.
3. **Por esquina / manzana** solo cuando el comunicado o la falla es hiperlocal.

Los textos `entre X y Y` describen **ubicación dentro de la cuadra**; para cortes masivos suele alcanzar la **calle** o el **nodo/OLT** técnico, no cada entre-calle.

---

## 12. Límites de este documento

- No reemplaza **mapas oficiales**, catastro municipal ni coordenadas GPS.
- No lista todas las calles ni barrios (son cientos); describe **cómo se construyen** las direcciones típicas.
- Si en el futuro hay reglas de negocio propias (zonas de red, sectores de corte), conviene agregar una sección **“Sectores internos ISP”** sin mezclarla con nomenclatura postal.

---

## 13. Referencias rápidas internas (sistema de gestión)

Campos habituales en ficha de contrato:

- **`domicilio`:** aplicar las reglas de este documento.
- **`localidad`:** `General Pico` u otra; usar siempre en conjunto con `domicilio`.

Formatos vistos en datos de prueba del proyecto (referencia de estilo, no datos reales de clientes):

- `Calle 15 Nro 1234` + `General Pico`
- `Calle 7 Nro 315 esq 2` + `General Pico`
- `Calle 9 100` + `General Pico`
- `Ruta 1 km 5` + `Dorila`

---