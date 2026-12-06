<?php

declare(strict_types=1);

// Configuración compartida: lectura del archivo .env, conexión a MySQL y registro de eventos.

// todos los archivos de entrada (public/*.php y herramientas/*.php) incluyen este archivo.
// No se usa Composer: las clases se cargan con require_once.


require_once __DIR__ . '/ClienteRapyd.php';
require_once __DIR__ . '/ProcesadorPagos.php';

const RUTA_PROYECTO = __DIR__ . '/..';

/**
 * Devuelve una variable de configuración. Las variables del entorno real tienen prioridad
 * sobre las del archivo .env, que solo se lee una vez.
 */
function configuracion(string $clave, ?string $porDefecto = null): ?string
{
    static $valoresArchivo = null;

    if ($valoresArchivo === null) {
        $valoresArchivo = leerArchivoEntorno(RUTA_PROYECTO . '/.env');
    }

    $valorReal = getenv($clave);
    if ($valorReal !== false && $valorReal !== '') {
        return $valorReal;
    }

    $valor = $valoresArchivo[$clave] ?? '';

    return $valor === '' ? $porDefecto : $valor;
}

/** Variable obligatoria: el error nombra la variable, nunca su valor (no filtra secretos). */
function configuracionObligatoria(string $clave): string
{
    $valor = configuracion($clave);
    if ($valor === null) {
        throw new RuntimeException("Falta la variable de configuración obligatoria \"{$clave}\" en el archivo .env.");
    }

    return $valor;
}

function configuracionBooleana(string $clave, bool $porDefecto): bool
{
    $valor = configuracion($clave);

    return $valor === null ? $porDefecto : in_array(strtolower($valor), ['1', 'true', 'si', 'yes', 'on'], true);
}

/**
 * Lee un archivo con líneas CLAVE=valor. Ignora líneas vacías y comentarios (#).
 *
 * @return array<string, string>
 */
function leerArchivoEntorno(string $ruta): array
{
    if (!is_file($ruta)) {
        return [];
    }

    $valores = [];
    foreach (file($ruta, FILE_IGNORE_NEW_LINES) ?: [] as $linea) {
        $linea = trim($linea);
        if ($linea === '' || str_starts_with($linea, '#') || !str_contains($linea, '=')) {
            continue;
        }

        [$clave, $valor] = array_map('trim', explode('=', $linea, 2));
        // Quita comillas envolventes: CLAVE="valor" o CLAVE='valor'.
        if (strlen($valor) >= 2 && ($valor[0] === '"' || $valor[0] === "'") && str_ends_with($valor, $valor[0])) {
            $valor = substr($valor, 1, -1);
        }
        $valores[$clave] = $valor;
    }

    return $valores;
}

/**
 * Abre la conexión PDO a MySQL con las opciones seguras:
 * excepciones ante errores y sentencias preparadas reales (no emuladas).
 */
function conectarBaseDatos(): PDO
{
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        configuracion('DB_HOST', '127.0.0.1'),
        (int) configuracion('DB_PORT', '3306'),
        configuracionObligatoria('DB_DATABASE'),
    );

    return new PDO($dsn, configuracionObligatoria('DB_USERNAME'), configuracion('DB_PASSWORD', ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

/** Crea el cliente de Rapyd con las claves del .env. Solo se permite el entorno Sandbox. */
function crearClienteRapyd(): ClienteRapyd
{
    $urlBase = configuracion('RAPYD_BASE_URL', 'https://sandboxapi.rapyd.net');
    $partesUrl = parse_url((string) $urlBase);
    if (($partesUrl['scheme'] ?? null) !== 'https' || ($partesUrl['host'] ?? null) !== 'sandboxapi.rapyd.net') {
        throw new RuntimeException('Esta prueba solo trabaja contra Rapyd Sandbox (https://sandboxapi.rapyd.net).');
    }

    return new ClienteRapyd(
        configuracionObligatoria('RAPYD_ACCESS_KEY'),
        configuracionObligatoria('RAPYD_SECRET_KEY'),
        (string) $urlBase,
    );
}

/**
 * Escribe un evento en storage/logs/app.log, una línea JSON por evento.
 * Nunca se deben pasar claves, firmas ni datos de tarjeta en $contexto.
 *
 * @param array<string, mixed> $contexto
 */
function registrarEvento(string $nivel, string $mensaje, array $contexto = []): void
{
    $linea = json_encode([
        'fecha' => gmdate('c'),
        'nivel' => $nivel,
        'mensaje' => $mensaje,
        'contexto' => $contexto,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    @file_put_contents(RUTA_PROYECTO . '/storage/logs/app.log', $linea . PHP_EOL, FILE_APPEND | LOCK_EX);
}

/** Escapa texto para mostrarlo en HTML (evita XSS). */
function escapar(mixed $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** @param array<string, mixed> $contenido */
function responderJson(int $codigoHttp, array $contenido): never
{
    http_response_code($codigoHttp);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($contenido, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// Nunca mostrar errores internos al usuario en producción.
if (configuracion('APP_ENV', 'local') === 'production') {
    ini_set('display_errors', '0');
}
