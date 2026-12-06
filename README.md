# VirtualPay — Integración con la pasarela Rapyd (PHP puro)

Prueba técnica para Desarrollador Backend PHP. La aplicación integra la pasarela **Rapyd** (antes PayU GPO) en modo **Sandbox** para:

1. **Recibir notificaciones (webhooks)** de cambio de estado de las transacciones y, cuando un pago se completa, **aumentar el saldo de la billetera** del usuario.
2. **Consultar el estado de una transacción** en la API de Rapyd.
3. Ofrecer un **formulario web** para ingresar el ID de la transacción y ver su estado.

Está hecha en **PHP puro**: sin frameworks, sin Composer y sin carpeta `vendor/`.

---

## 1. Requisitos

| Herramienta | Versión |
|---|---|
| PHP | 8.1 o superior, con las extensiones `pdo_mysql`, `curl` y `json` |
| MySQL | 8.0 o superior |
| Cuenta de Rapyd | Solo para el Sandbox: claves de prueba y registro del webhook |

Para comprobar PHP y sus extensiones:

```bash
php -v
php -m
```

En la lista de `php -m` deben aparecer `curl` y `pdo_mysql`. En Windows, si faltan, quite el `;` de las líneas `extension=curl` y `extension=pdo_mysql` del archivo `php.ini`.

---

## 2. Instalación

### 2.1 Crear la base de datos

`schema.sql` crea la base `virtualsoft_payments` con sus tablas, y `seed.sql` crea un usuario de prueba (id 1) con su billetera en COP.

**En CMD o Git Bash:**

```bash
mysql -u root -p < database/schema.sql
mysql -u root -p < database/seed.sql
```

**En PowerShell**, que no admite `<`:

```powershell
Get-Content database/schema.sql | mysql -u root -p
Get-Content database/seed.sql | mysql -u root -p
```

Si `mysql` no está en el `PATH` (habitual con XAMPP), usa la ruta completa del cliente, por ejemplo:

```powershell
Get-Content database/schema.sql | C:\xampp\mysql\bin\mysql.exe -u root -p
```

Si la base ya existía de una prueba anterior, bórrela antes con `DROP DATABASE virtualsoft_payments;`, porque `schema.sql` crea las tablas sin `IF NOT EXISTS`.

### 2.2 Configurar el archivo `.env`

Copie la plantilla y complete los valores:

```bash
copy .env.example .env
```

(En Git Bash o Linux use `cp .env.example .env`.)

| Variable | Qué poner |
|---|---|
| `APP_ENV` | `local` en desarrollo; `production` para ocultar errores internos en el navegador |
| `APP_URL` | URL base de la aplicación, usada en las redirecciones del checkout (`http://localhost:8888`) |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE` | Servidor, puerto y nombre de la base (`virtualsoft_payments`) |
| `DB_USERNAME`, `DB_PASSWORD` | Usuario y clave de MySQL |
| `RAPYD_BASE_URL` | `https://sandboxapi.rapyd.net` (es el único valor permitido) |
| `RAPYD_ACCESS_KEY`, `RAPYD_SECRET_KEY` | Claves del Sandbox: Rapyd Client Portal → Developers → API access control |
| `RAPYD_CONNECT_TIMEOUT`, `RAPYD_TIMEOUT` | Tiempo máximo de conexión y de la petición completa, en segundos |
| `RAPYD_WEBHOOK_URL` | URL **completa** del webhook, idéntica a la registrada en Rapyd |
| `RAPYD_WEBHOOK_VERIFY_WITH_API` | `true` en Sandbox; `false` solo para probar en local con el simulador |

El archivo `.env` contiene secretos: no lo comparta, no lo suba a un repositorio y **no lo incluya en el ZIP de entrega**.

### 2.3 Iniciar el servidor

```bash
php -S localhost:8888 -t public
```

Abra **http://localhost:8888** en el navegador. Solo la carpeta `public/` queda expuesta, así que `.env`, `src/` y los logs no son accesibles desde el navegador.

Si Windows responde *"Intento de acceso a un socket no permitido"*, ese puerto está reservado: use otro, por ejemplo `9000` o `8080`, y actualice `APP_URL` y `RAPYD_WEBHOOK_URL` si cambia el puerto.

---

## 3. Cómo probar

### 3.1 Prueba local, sin internet

Sirve para ver todo el flujo sin una URL pública. En `.env` deje:

```text
RAPYD_WEBHOOK_URL=http://localhost:8888/webhook.php
RAPYD_WEBHOOK_VERIFY_WITH_API=false
```

Las claves de Rapyd pueden ser cualquier texto en esta prueba, porque el simulador firma con las mismas claves que verifica el servidor.

1. Cree una transacción pendiente de 50.000 COP para el usuario 1:

   ```bash
   mysql -u root -p -e "INSERT INTO virtualsoft_payments.transactions (user_id, reference_code, amount, currency) VALUES (1, 'VP-PRUEBA-1', 50000.00, 'COP');"
   ```

2. Con el servidor encendido, en otra terminal, envíe un webhook firmado de pago completado:

   ```bash
   php herramientas/simular-webhook.php --referencia=VP-PRUEBA-1 --monto=50000
   ```

   Respuesta esperada: `HTTP 200 {"success":true,"data":{"outcome":"processed"}}`.

3. Revise el resultado: la transacción queda `approved` y el saldo pasa de 0 a 50000.00.

   ```bash
   mysql -u root -p -e "SELECT reference_code, status, credited_at FROM virtualsoft_payments.transactions; SELECT balance FROM virtualsoft_payments.wallets;"
   ```

Otros casos que puede probar:

| Comando | Resultado esperado |
|---|---|
| Repetir el paso 2 con `--id-webhook=wh_uno` dos veces | La segunda vez `duplicate`; el saldo no cambia |
| Agregar `--firma-falsa` | `HTTP 401`; no cambia nada |
| `--monto=99999` (no coincide con la transacción) | No se aprueba ni se acredita |
| `--estado=ERR` sobre una transacción pendiente | La transacción queda `failed` |
| `--estado=ACT` sobre una transacción ya aprobada | Sigue `approved`; un estado final no retrocede |
| `--referencia=NO-EXISTE` | `unknown_reference`; no cambia nada |

### 3.2 Prueba real con Rapyd Sandbox

1. Arranque el servidor (`php -S localhost:8888 -t public`).
2. En `.env` ponga las claves reales del Sandbox y `RAPYD_WEBHOOK_VERIFY_WITH_API=true`.
3. Rapyd necesita una URL pública para enviar los webhooks. Exponga el servidor local con un túnel, por ejemplo [ngrok](https://ngrok.com/):

   ```bash
   ngrok http 8888
   ```

4. En Rapyd Client Portal → Developers → Webhooks, registre `https://SU-SUBDOMINIO.ngrok-free.app/webhook.php`, active los eventos de pagos y copie **esa misma URL** en `RAPYD_WEBHOOK_URL`.
5. Cree un depósito. Esto registra la transacción `pending` y devuelve la URL de pago de Rapyd:

   ```bash
   php herramientas/crear-deposito.php --usuario=1 --monto=50000
   ```

6. Abra la URL de pago y pague con una tarjeta de prueba del Sandbox. Rapyd enviará el webhook `PAYMENT_COMPLETED` y el saldo se acreditará.
7. Copie el ID del pago (`payment_...`) del panel de Rapyd y consúltelo en el formulario de http://localhost:8888.

> **Importante:** la URL gratuita de ngrok cambia cada vez que reinicia el túnel. Si eso ocurre, actualícela en `.env` **y** en el portal de Rapyd; de lo contrario todos los webhooks se rechazarán con `401`. Los planes gratuitos permiten reservar un dominio estático desde el panel de ngrok.

`APP_URL` puede seguir apuntando a `http://localhost:8888`, porque el navegador que paga el checkout se ejecuta en la misma máquina.

---

## 4. Lógica implementada

### 4.1 Estructura

```text
virtualpay/
├── public/                      # Única carpeta expuesta por el servidor
│   ├── index.php                # Formulario y consulta del estado de una transacción
│   └── webhook.php              # Receptor de notificaciones de Rapyd
├── src/
│   ├── configuracion.php        # Lee .env, conecta a MySQL, escribe el log
│   ├── ClienteRapyd.php         # Firma de peticiones, consulta de pagos, verificación de webhooks
│   └── ProcesadorPagos.php      # Reglas de negocio: estados, acreditación, importes
├── herramientas/
│   ├── crear-deposito.php       # Crea un depósito de prueba en Rapyd Sandbox
│   └── simular-webhook.php      # Envía un webhook firmado al servidor local
├── database/
│   ├── schema.sql               # Estructura de la base de datos
│   └── seed.sql                 # Usuario de prueba con su billetera
├── storage/logs/                # app.log: un evento por línea en JSON
└── .env.example                 # Plantilla de configuración
```

### 4.2 Consulta del estado (`public/index.php`)

1. El usuario escribe el ID de la transacción (`payment_...`) y pulsa **Consultar**.
2. Se valida el formato del ID antes de llamar a Rapyd.
3. `ClienteRapyd::consultarPago()` hace `GET /v1/payments/{id}` con las cabeceras firmadas que exige Rapyd: `access_key`, `salt`, `timestamp` y `signature`.
4. Se muestran el estado en Rapyd, el monto, la referencia y, si existe, la transacción local con su estado y si el saldo ya se acreditó.
5. Los errores se muestran como mensajes amigables: ID inválido, pago no encontrado o Rapyd no disponible. Toda salida se escapa con `htmlspecialchars` para evitar XSS.

### 4.3 Recepción de webhooks (`public/webhook.php`)

```text
Rapyd ──POST──> webhook.php
                  │ 1. ¿Método POST, JSON y menos de 1 MiB?          si no → 405 / 415 / 413
                  │ 2. ¿La firma es válida y el timestamp es reciente? si no → 401
                  │ 3. ¿Es un evento de pago (PAYMENT_*)?             si no → 200 ignored
                  │ 4. Consultar el pago en la API de Rapyd           si falla → 503 (Rapyd reintenta)
                  │ 5. Buscar la transacción local por la referencia  si no existe → 200 unknown_reference
                  │ 6. Transacción SQL:
                  │      a. bloquear la transacción (SELECT ... FOR UPDATE)
                  │      b. registrar la notificación                 si ya existía → 200 duplicate
                  │      c. guardar el intento de pago
                  │      d. cambiar el estado si la regla lo permite
                  │      e. si quedó aprobada y no estaba acreditada → sumar el saldo
                  └─> 200 processed
```

**Firma del webhook.** Rapyd firma cada notificación con `BASE64(HMAC-SHA256(url + salt + timestamp + access_key + secret_key + cuerpo))`. La aplicación calcula la firma esperada y la compara con `hash_equals`, que tarda lo mismo acierte o falle y así no da pistas a un atacante. Por eso `RAPYD_WEBHOOK_URL` debe ser idéntica a la registrada en Rapyd.

**Antigüedad del timestamp.** Además de la firma, se rechazan los webhooks cuyo `timestamp` difiera de la hora del servidor en más de **300 segundos** (pasado o futuro). Esto limita los ataques de *replay*: una firma válida capturada no sirve indefinidamente. Requiere que el reloj del servidor esté sincronizado.

**Confirmación con la API.** Aunque la firma sea válida, el estado se vuelve a consultar en Rapyd antes de cambiar nada. Así se usa siempre el estado vigente, incluso si los webhooks llegan desordenados.

**Equivalencia de estados.**

| Rapyd | Significado | Estado local |
|---|---|---|
| `ACT` | Activo, esperando el pago | `pending` |
| `CLO` | Completado | `approved` y se acredita el saldo |
| `CAN` / `EXP` | Cancelado / expirado | `cancelled` |
| `ERR` | Error | `failed` |
| `REV` | Reversado | Se registra; el estado no cambia |

**Reglas de cambio de estado.** `approved` es final, y ningún estado terminal vuelve a `pending`. Esto protege contra webhooks tardíos.

### 4.4 Protección contra acreditar dos veces

Rapyd puede enviar el mismo webhook varias veces, o varios webhooks del mismo pago. Hay tres protecciones:

1. **Webhook repetido:** `payment_notifications.notification_key` (el ID `wh_...`) es `UNIQUE`. Si el insert falla por clave duplicada, se responde `duplicate` sin hacer nada.
2. **Webhooks simultáneos:** la fila de la transacción se bloquea con `SELECT ... FOR UPDATE`. El segundo proceso espera a que el primero termine y luego ve `credited_at` ya lleno.
3. **Última barrera en la base de datos:** `wallet_movements(transaction_id, movement_type)` es `UNIQUE`, así que es imposible insertar dos créditos para la misma transacción.

Además, todo ocurre en **una sola transacción SQL**: si algo falla a mitad de camino, se revierte todo y el webhook puede reintentarse.

### 4.5 Importes sin errores de redondeo

Los importes nunca se manejan como `float`: `ProcesadorPagos::aCentavos()` los convierte a centavos (enteros), se suman como enteros y `aDecimal()` los vuelve a texto para MySQL. Si un importe trae más de 2 decimales se rechaza en vez de redondearse. Antes de aprobar, se verifica que el monto y la moneda del pago coincidan con los de la transacción local.

### 4.6 Seguridad

- Las claves solo están en `.env`, que no se muestra en logs ni en mensajes de error y **no debe incluirse en el ZIP de entrega**.
- Todas las consultas SQL usan sentencias preparadas (PDO con `ATTR_EMULATE_PREPARES = false`).
- Las peticiones a Rapyd verifican el certificado TLS y tienen tiempos máximos de espera. En Windows, si PHP no tiene CA bundle configurado, se usa el almacén de certificados del sistema (`CURLSSLOPT_NATIVE_CA`) sin desactivar la verificación.
- Solo se permite el host del Sandbox (`sandboxapi.rapyd.net`) y siempre sobre `https`.
- Los webhooks se validan con firma HMAC en tiempo constante y con una ventana de timestamp de ±300 segundos.
- No se guardan datos de tarjeta: en `payment_notifications.payload` solo se guardan identificadores, estados e importes.
- El estado del pago nunca se confirma por la redirección del navegador, solo por el webhook verificado.

### 4.7 Códigos de respuesta del webhook

| Código | Cuándo | ¿Rapyd reintenta? |
|---|---|---|
| 200 | Procesado, duplicado, ignorado o referencia desconocida | No |
| 400 | JSON o estructura inválida | — |
| 401 | Firma inválida o timestamp fuera de la ventana | — |
| 405 / 413 / 415 | Método distinto de POST / cuerpo mayor a 1 MiB / no es JSON | — |
| 503 | No se pudo confirmar el pago con Rapyd | Sí |
| 500 | Error interno (detalle en `storage/logs/app.log`) | Sí |

---

## 5. Solución de problemas

| Síntoma | Causa probable / solución |
|---|---|
| `401 Firma inválida` en webhooks reales | `RAPYD_WEBHOOK_URL` no coincide exactamente con la registrada en Rapyd (protocolo, dominio, ruta o barra final), el reloj del equipo está desfasado más de 5 minutos, o reinició ngrok y cambió la URL |
| `503 Pasarela no disponible` | La app no pudo consultar el pago en Rapyd: revise la conexión a internet, las claves y `RAPYD_BASE_URL`. Rapyd reintentará el webhook |
| `415 Se esperaba application/json` | El emisor no envía `Content-Type: application/json` |
| Error de conexión a MySQL | El servicio no está encendido o `DB_HOST`/`DB_PORT`/`DB_DATABASE` no corresponden. En Windows puede haber varios servicios MySQL; compruebe cuál escucha en el puerto configurado |
| `SSL certificate problem` | El PHP no tiene CA bundle. El proyecto usa el almacén de certificados de Windows; si aun así falla, configure `curl.cainfo` en `php.ini` apuntando a un `cacert.pem` |
| El puerto 8888 está ocupado | Use otro puerto (`9000`, `8080`) y actualice `APP_URL` y la URL del webhook |
| `ngrok: authentication failed … too old` | Actualice ngrok (`ngrok update` o descárguelo de ngrok.com) |
| `mysql` no se reconoce | El cliente no está en el `PATH`; use la ruta completa (por ejemplo `C:\xampp\mysql\bin\mysql.exe`) |
| ngrok muestra una página de advertencia | Es el aviso del plan gratuito para navegadores; los webhooks servidor-a-servidor no lo reciben |

Los eventos se registran en `storage/logs/app.log`, una línea JSON por evento, útil para diagnosticar webhooks y errores.

---

## 6. Limitaciones conocidas

- No hay pruebas automáticas; la verificación se hace con `herramientas/simular-webhook.php` (sección 3.1).
- El servidor integrado de PHP (`php -S`) es solo para desarrollo; en producción se usaría Apache o Nginx con `public/` como raíz.
- Un reverso (`REV`) se registra pero no descuenta el saldo; eso requeriría una regla de negocio definida por el cliente.
- El formulario de consulta no tiene límite de peticiones; en producción convendría añadir *rate limiting* para no agotar la cuota de la API de la pasarela.
- Solo se admite el entorno Sandbox de Rapyd; para producción habría que permitir otro host y usar credenciales reales.

---

## 7. Entrega

- Código fuente comprimido en un ZIP.
- Este README con las instrucciones y la explicación de la lógica.

El ZIP de entrega **no debe incluir** `.env` (contiene secretos), `.git/` ni los logs de `storage/logs/`.
