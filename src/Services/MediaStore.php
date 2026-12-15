<?php
declare(strict_types=1);

namespace Chat\Services;

use Chat\Core\ApiException;
use Chat\Core\Config;
use Chat\Core\Db;
use PDO;

/**
 * Almacenamiento de archivos. Dos modos (MEDIA_DRIVER en .env):
 *  - db (por defecto): en la tabla media_chunks, en trozos de 1 MB. Todos los servidores web comparten los archivos.
 *  - local: en storage/media de ESTE servidor (solo si hay un unico servidor web o un disco compartido).
 * En ambos casos solo se sirven por api/media/{id} con sesion iniciada. Se valida el tipo real con finfo.
 * media_path guarda "db:<clave>" o la ruta relativa local.
 */
final class MediaStore
{
    private const IMAGE = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    private const VIDEO = ['video/mp4' => 'mp4', 'video/3gpp' => '3gp', 'video/quicktime' => 'mov'];
    private const AUDIO = ['audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/amr' => 'amr', 'audio/webm' => 'webm', 'audio/x-m4a' => 'm4a', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav'];
    private const DOC_EXT = [
        'pdf' => 'application/pdf', 'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'txt' => 'text/plain', 'csv' => 'text/csv', 'zip' => 'application/zip',
    ];

    private const CHUNK = 1048576;

    public static function driver(): string
    {
        return Config::get('MEDIA_DRIVER', 'db') === 'local' ? 'local' : 'db';
    }

    public static function base(): string
    {
        return ROOT . '/storage/media';
    }

    public static function maxBytes(): int
    {
        return max(1, (int) Config::get('MAX_UPLOAD_MB', '16')) * 1048576;
    }

    /** @param array{tmp_name:string,name:string,size:int,error:int} $file @return array{type:string,mime:string,name:string,size:int,path:string} */
    public static function saveUpload(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new ApiException(($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE
                ? 'El archivo supera el tamano maximo permitido.' : 'No se pudo recibir el archivo.');
        }
        if (!is_uploaded_file($file['tmp_name']) && !(defined('CHAT_TESTING') && is_file($file['tmp_name']))) {
            throw new ApiException('Archivo invalido.');
        }
        $size = (int) filesize($file['tmp_name']);
        if ($size <= 0 || $size > self::maxBytes()) {
            throw new ApiException('El archivo esta vacio o supera ' . (self::maxBytes() / 1048576) . ' MB.');
        }
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: 'application/octet-stream';
        $origExt = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));

        if (isset(self::IMAGE[$detected])) {
            [$type, $mime, $ext] = ['image', $detected, self::IMAGE[$detected]];
        } elseif (isset(self::VIDEO[$detected])) {
            [$type, $mime, $ext] = ['video', $detected, self::VIDEO[$detected]];
        } elseif (isset(self::AUDIO[$detected]) || ($detected === 'video/webm' && $origExt === 'webm')) {
            $mime = isset(self::AUDIO[$detected]) ? $detected : 'audio/webm';
            [$type, $ext] = ['audio', self::AUDIO[$mime]];
        } elseif (isset(self::DOC_EXT[$origExt])) {
            // Office/zip/csv/txt: finfo no es fiable; se acepta por extension en lista blanca,
            // pero nunca si el contenido es ejecutable o web (se valida que no sea html/php/svg).
            if (preg_match('#^(text/html|text/x-php|image/svg\+xml|application/x-(httpd-php|executable|dosexec)|application/x-msdownload)#', $detected)) {
                throw new ApiException('Tipo de archivo no permitido.');
            }
            [$type, $mime, $ext] = ['document', self::DOC_EXT[$origExt], $origExt];
        } else {
            throw new ApiException('Tipo de archivo no permitido (' . $detected . ').');
        }

        $name = self::safeName((string) $file['name'], $ext);
        $bin = file_get_contents($file['tmp_name']);
        if ($bin === false) {
            throw new ApiException('No se pudo leer el archivo.', 500);
        }
        $path = self::saveBinary($bin, $ext);
        return ['type' => $type, 'mime' => $mime, 'name' => $name, 'size' => $size, 'path' => $path];
    }

    public static function saveBinary(string $bin, string $ext): string
    {
        $ext = preg_replace('/[^a-z0-9]/', '', strtolower($ext)) ?: 'bin';
        if (self::driver() === 'db') {
            $key = bin2hex(random_bytes(16)) . '.' . $ext;
            $pdo = Db::pdo();
            $pdo->beginTransaction();
            try {
                $st = $pdo->prepare('INSERT INTO media_chunks (media_key, seq, data) VALUES (?, ?, ?)');
                foreach (str_split($bin, self::CHUNK) as $i => $chunk) {
                    $st->bindValue(1, $key);
                    $st->bindValue(2, $i, PDO::PARAM_INT);
                    $st->bindValue(3, $chunk, PDO::PARAM_LOB); // binario: sin conversion de caracteres
                    $st->execute();
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            return 'db:' . $key;
        }
        $path = self::targetPath($ext);
        if (file_put_contents(self::base() . '/' . $path, $bin) === false) {
            throw new \RuntimeException('No se pudo escribir en storage/media (permisos?).');
        }
        return $path;
    }

    public static function exists(string $path): bool
    {
        if (str_starts_with($path, 'db:')) {
            return (bool) Db::val('SELECT 1 FROM media_chunks WHERE media_key = ? AND seq = 0', [substr($path, 3)]);
        }
        return self::resolve($path) !== null;
    }

    public static function size(string $path): int
    {
        if (str_starts_with($path, 'db:')) {
            return (int) Db::val('SELECT COALESCE(SUM(LENGTH(data)), 0) FROM media_chunks WHERE media_key = ?', [substr($path, 3)]);
        }
        $full = self::resolve($path);
        return $full ? (int) filesize($full) : 0;
    }

    public static function read(string $path): string
    {
        if (str_starts_with($path, 'db:')) {
            $out = '';
            foreach (Db::all('SELECT data FROM media_chunks WHERE media_key = ? ORDER BY seq', [substr($path, 3)]) as $r) {
                $out .= $r['data'];
            }
            if ($out === '') {
                throw new \RuntimeException('Archivo no encontrado en la base.');
            }
            return $out;
        }
        $full = self::resolve($path);
        $data = $full ? file_get_contents($full) : false;
        if ($data === false) {
            throw new \RuntimeException('Archivo no encontrado en el servidor.');
        }
        return $data;
    }

    /** Escribe en la salida los bytes [$start, $end] sin cargar todo el archivo en memoria. */
    public static function streamRange(string $path, int $start, int $end): void
    {
        if (str_starts_with($path, 'db:')) {
            $key = substr($path, 3);
            for ($seq = intdiv($start, self::CHUNK), $last = intdiv($end, self::CHUNK); $seq <= $last; $seq++) {
                $chunk = (string) Db::val('SELECT data FROM media_chunks WHERE media_key = ? AND seq = ?', [$key, $seq]);
                $from = $seq === intdiv($start, self::CHUNK) ? $start - $seq * self::CHUNK : 0;
                $to = $seq === $last ? $end - $seq * self::CHUNK : strlen($chunk) - 1;
                echo substr($chunk, $from, $to - $from + 1);
                flush();
            }
            return;
        }
        $full = self::resolve($path);
        $fh = $full ? fopen($full, 'rb') : false;
        if (!$fh) {
            return;
        }
        fseek($fh, $start);
        $left = $end - $start + 1;
        while ($left > 0 && !feof($fh)) {
            $chunk = fread($fh, min(65536, $left));
            if ($chunk === false) {
                break;
            }
            echo $chunk;
            $left -= strlen($chunk);
        }
        fclose($fh);
    }

    /** Ruta absoluta segura (anti path-traversal) del modo local, o null. */
    public static function resolve(string $relPath): ?string
    {
        if (str_starts_with($relPath, 'db:')) {
            return null;
        }
        $full = realpath(self::base() . '/' . $relPath);
        $base = realpath(self::base());
        if ($full === false || $base === false || !str_starts_with($full, $base . DIRECTORY_SEPARATOR) || !is_file($full)) {
            return null;
        }
        return $full;
    }

    public static function extensionForMime(?string $mime, ?string $fileName): string
    {
        $mime = strtolower(trim(explode(';', (string) $mime)[0]));
        $all = self::IMAGE + self::VIDEO + self::AUDIO + ['image/gif' => 'gif', 'application/pdf' => 'pdf'];
        if (isset($all[$mime])) {
            return $all[$mime];
        }
        $ext = strtolower(pathinfo((string) $fileName, PATHINFO_EXTENSION));
        return isset(self::DOC_EXT[$ext]) ? $ext : 'bin';
    }

    private static function targetPath(string $ext): string
    {
        $dir = gmdate('Y/m');
        $abs = self::base() . '/' . $dir;
        if (!is_dir($abs) && !@mkdir($abs, 0775, true) && !is_dir($abs)) {
            throw new \RuntimeException('No se pudo crear ' . $abs);
        }
        return $dir . '/' . bin2hex(random_bytes(16)) . '.' . preg_replace('/[^a-z0-9]/', '', strtolower($ext));
    }

    private static function safeName(string $name, string $ext): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        $base = trim(preg_replace('/[^\p{L}\p{N} ._()-]+/u', '_', $base) ?? '', ' ._');
        return mb_substr($base !== '' ? $base : 'archivo', 0, 80) . '.' . $ext;
    }
}
