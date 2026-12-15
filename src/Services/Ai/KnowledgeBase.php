<?php
declare(strict_types=1);

namespace Chat\Services\Ai;

use Chat\Core\ApiException;
use Chat\Core\Config;
use Chat\Core\Db;
use Chat\Core\Log;

/**
 * Base de conocimiento de la IA: documentos de texto que se pueden crear, editar, activar/desactivar y eliminar.
 * Busqueda por palabras clave (BM25) sobre fragmentos, sin servicios externos: si los documentos activos son
 * pocos (AI_KB_INLINE_CHARS), la IA los recibe completos; si no, recibe los fragmentos mas relevantes.
 */
final class KnowledgeBase
{
    public const MAX_CHARS = 300000;
    private const CHUNK = 900;

    private const STOP = ['de', 'la', 'que', 'el', 'en', 'y', 'a', 'los', 'del', 'se', 'las', 'por', 'un', 'para', 'con', 'no', 'una', 'su', 'al',
        'lo', 'como', 'mas', 'pero', 'sus', 'le', 'ya', 'o', 'este', 'si', 'porque', 'esta', 'entre', 'cuando', 'muy', 'sin', 'sobre', 'tambien',
        'me', 'hasta', 'hay', 'donde', 'quien', 'desde', 'todo', 'nos', 'durante', 'todos', 'uno', 'les', 'ni', 'contra', 'otros', 'ese', 'eso',
        'ante', 'ellos', 'e', 'esto', 'mi', 'antes', 'algunos', 'que', 'unos', 'yo', 'otro', 'otras', 'otra', 'el', 'tanto', 'esa', 'estos', 'mucho',
        'quienes', 'nada', 'muchos', 'cual', 'poco', 'ella', 'estar', 'estas', 'algunas', 'algo', 'nosotros', 'tu', 'te', 'ti', 'vos', 'es', 'son',
        'fue', 'ser', 'tengo', 'tiene', 'tienen', 'hola', 'buenas', 'buen', 'dia', 'dias', 'tardes', 'noches', 'gracias', 'favor', 'quiero', 'necesito',
        'puedo', 'pueden', 'saber', 'consulta', 'consultar', 'ok', 'bueno', 'q', 'x', 'che', 'estoy', 'esta', 'estan'];

    // ------------------------------------------------------------------ CRUD

    public static function list(): array
    {
        return array_map(static fn ($r) => [
            'id' => (int) $r['id'], 'title' => $r['title'], 'is_active' => (bool) $r['is_active'], 'chars' => (int) $r['chars'],
            'source_name' => $r['source_name'], 'updated_at' => str_replace(' ', 'T', (string) $r['updated_at']) . 'Z', 'updated_by' => $r['updated_by_name'],
        ], Db::all('SELECT d.id, d.title, d.is_active, CHAR_LENGTH(d.content) AS chars, d.source_name, d.updated_at, o.name AS updated_by_name
                    FROM ai_documents d LEFT JOIN operators o ON o.id = d.updated_by ORDER BY d.is_active DESC, d.title'));
    }

    public static function get(int $id): array
    {
        $r = Db::one('SELECT id, title, content, is_active, source_name, updated_at FROM ai_documents WHERE id = ?', [$id]);
        if (!$r) {
            throw new ApiException('Documento no encontrado', 404);
        }
        return ['id' => (int) $r['id'], 'title' => $r['title'], 'content' => $r['content'], 'is_active' => (bool) $r['is_active'],
            'source_name' => $r['source_name'], 'updated_at' => str_replace(' ', 'T', (string) $r['updated_at']) . 'Z'];
    }

    public static function create(string $title, string $content, ?string $sourceName, int $opId): int
    {
        [$title, $content] = self::validate($title, $content);
        return Db::insert('INSERT INTO ai_documents (title, content, is_active, source_name, created_by, updated_by) VALUES (?,?,1,?,?,?)',
            [$title, $content, $sourceName !== null ? mb_substr($sourceName, 0, 255) : null, $opId, $opId]);
    }

    public static function update(int $id, array $in, int $opId): void
    {
        $cur = self::get($id);
        $title = array_key_exists('title', $in) ? (string) $in['title'] : $cur['title'];
        $content = array_key_exists('content', $in) ? (string) $in['content'] : $cur['content'];
        [$title, $content] = self::validate($title, $content);
        $active = array_key_exists('is_active', $in) ? (!empty($in['is_active']) && $in['is_active'] !== '0' ? 1 : 0) : (int) $cur['is_active'];
        Db::exec('UPDATE ai_documents SET title = ?, content = ?, is_active = ?, updated_by = ? WHERE id = ?', [$title, $content, $active, $opId, $id]);
    }

    public static function delete(int $id): void
    {
        self::get($id);
        Db::exec('DELETE FROM ai_documents WHERE id = ?', [$id]);
    }

    private static function validate(string $title, string $content): array
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
        $content = trim(str_replace(["\r\n", "\r"], "\n", $content));
        if ($title === '' || $content === '') {
            throw new ApiException('El titulo y el contenido son obligatorios.');
        }
        if (mb_strlen($title) > 200) {
            throw new ApiException('El titulo supera los 200 caracteres.');
        }
        if (mb_strlen($content) > self::MAX_CHARS) {
            throw new ApiException('El documento supera los ' . number_format(self::MAX_CHARS, 0, ',', '.') . ' caracteres: dividilo en varios.');
        }
        return [$title, $content];
    }

    // ------------------------------------------------------------------ archivos

    /** Extrae el texto de un archivo subido (.txt .md .csv .docx .pdf). */
    public static function textFromUpload(array $file): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new ApiException('No se pudo recibir el archivo.');
        }
        if ((int) $file['size'] > 10 * 1024 * 1024) {
            throw new ApiException('El archivo supera los 10 MB.');
        }
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $path = (string) $file['tmp_name'];
        $text = match ($ext) {
            'txt', 'md', 'csv' => self::utf8((string) file_get_contents($path)),
            'docx' => self::docxText($path),
            'pdf' => self::pdfText($path),
            default => throw new ApiException('Formato no admitido. Usa .txt, .md, .csv, .docx o .pdf (o pega el texto).'),
        };
        $text = trim(preg_replace("/\n{3,}/", "\n\n", str_replace(["\r\n", "\r"], "\n", $text)) ?? '');
        if ($text === '') {
            throw new ApiException('El archivo no tiene texto para extraer' . ($ext === 'pdf' ? ' (si es un PDF escaneado, no contiene texto: copialo a mano).' : '.'));
        }
        return $text;
    }

    private static function utf8(string $s): string
    {
        if (str_starts_with($s, "\xEF\xBB\xBF")) {
            $s = substr($s, 3);
        }
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }

    private static function docxText(string $path): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new ApiException('Falta la extension zip de PHP para leer .docx (apt install php-zip).', 500);
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new ApiException('El .docx esta danado o no es un documento de Word.');
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if ($xml === false) {
            throw new ApiException('El .docx no tiene contenido legible.');
        }
        $xml = preg_replace(['~</w:p>~', '~<w:tab/>~', '~<w:br[^>]*/>~'], ["\n", "\t", "\n"], $xml) ?? '';
        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function pdfText(string $path): string
    {
        $bin = trim((string) @shell_exec('command -v pdftotext 2>/dev/null'));
        if ($bin === '') {
            throw new ApiException('Para leer PDF hace falta instalar poppler-utils en el servidor (apt install poppler-utils), o pega el texto.', 422);
        }
        $out = @shell_exec(escapeshellarg($bin) . ' -layout -enc UTF-8 ' . escapeshellarg($path) . ' - 2>/dev/null');
        return self::utf8((string) $out);
    }

    // ------------------------------------------------------------------ busqueda

    /**
     * Reparte los documentos activos: los que entran en AI_KB_INLINE_CHARS van COMPLETOS en las instrucciones de la IA
     * (de los mas cortos a los mas largos: los procedimientos suelen ser cortos), y el resto (por ejemplo un listado
     * de direcciones muy largo) se consulta por fragmentos. Asi un documento grande no hace que la IA deje de ver
     * los procedimientos completos.
     * @return array{inline:string, rest:list<string>}
     */
    public static function split(): array
    {
        $limit = max(0, (int) Config::get('AI_KB_INLINE_CHARS', '15000'));
        $docs = Db::all('SELECT title, content, CHAR_LENGTH(content) AS n FROM ai_documents WHERE is_active = 1 ORDER BY CHAR_LENGTH(content), title');
        $in = [];
        $rest = [];
        $used = 0;
        foreach ($docs as $d) {
            if ($used + (int) $d['n'] <= $limit) {
                $in[$d['title']][] = $d['content'];
                $used += (int) $d['n'];
            } else {
                $rest[] = $d['title'];
            }
        }
        ksort($in);
        $parts = [];
        foreach ($in as $title => $contents) {
            foreach ($contents as $c) {
                $parts[] = '### ' . $title . "\n" . $c;
            }
        }
        return ['inline' => implode("\n\n", $parts), 'rest' => array_values(array_unique($rest))];
    }

    /** Texto activo completo (si TODO entra en el limite) o null. */
    public static function inlineText(): ?string
    {
        $s = self::split();
        return ($s['inline'] !== '' && !$s['rest']) ? $s['inline'] : null;
    }

    public static function activeTitles(): array
    {
        return array_column(Db::all('SELECT title FROM ai_documents WHERE is_active = 1 ORDER BY title'), 'title');
    }

    /** @return list<array{title:string, text:string, score:float}> */
    public static function search(string $query, int $k = 5, ?array $onlyTitles = null): array
    {
        $q = array_values(array_unique(self::tokens($query)));
        if (!$q) {
            return [];
        }
        try {
            $docs = Db::all('SELECT title, content FROM ai_documents WHERE is_active = 1');
            if ($onlyTitles !== null) {
                $docs = array_values(array_filter($docs, static fn ($d) => in_array($d['title'], $onlyTitles, true)));
            }
        } catch (\Throwable $e) {
            Log::error('ai', 'Base de conocimiento: ' . $e->getMessage());
            return [];
        }
        $chunks = [];
        foreach ($docs as $d) {
            foreach (self::chunks((string) $d['content']) as $c) {
                $toks = array_merge(self::tokens($c), self::tokens((string) $d['title']), self::tokens((string) $d['title']));
                $chunks[] = ['title' => $d['title'], 'text' => $c, 'tf' => array_count_values($toks), 'len' => count($toks)];
            }
        }
        $n = count($chunks);
        if ($n === 0) {
            return [];
        }
        $avg = array_sum(array_column($chunks, 'len')) / $n ?: 1;
        $df = [];
        foreach ($q as $t) {
            $df[$t] = 0;
            foreach ($chunks as $c) {
                if (isset($c['tf'][$t])) {
                    $df[$t]++;
                }
            }
        }
        $k1 = 1.4;
        $b = 0.75;
        foreach ($chunks as &$c) {
            $s = 0.0;
            foreach ($q as $t) {
                $f = $c['tf'][$t] ?? 0;
                if ($f === 0) {
                    continue;
                }
                $idf = log(1 + ($n - $df[$t] + 0.5) / ($df[$t] + 0.5));
                $s += $idf * ($f * ($k1 + 1)) / ($f + $k1 * (1 - $b + $b * $c['len'] / $avg));
            }
            $c['score'] = $s;
        }
        unset($c);
        $hits = array_filter($chunks, static fn ($c) => $c['score'] > 0);
        usort($hits, static fn ($a, $b) => $b['score'] <=> $a['score']);
        return array_map(static fn ($c) => ['title' => $c['title'], 'text' => $c['text'], 'score' => round($c['score'], 3)], array_slice($hits, 0, $k));
    }

    /** Fragmentos de ~900 caracteres respetando parrafos. */
    public static function chunks(string $text): array
    {
        $paras = preg_split("/\n\s*\n/u", $text) ?: [];
        $out = [];
        $cur = '';
        foreach ($paras as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            while (mb_strlen($p) > self::CHUNK * 1.5) {   // parrafo enorme: se corta en oraciones
                $cut = mb_strrpos(mb_substr($p, 0, self::CHUNK), '. ');
                $cut = $cut !== false && $cut > 200 ? $cut + 1 : self::CHUNK;
                $piece = trim(mb_substr($p, 0, $cut));
                $p = trim(mb_substr($p, $cut));
                if ($cur !== '') { $out[] = $cur; $cur = ''; }
                $out[] = $piece;
            }
            if ($cur !== '' && mb_strlen($cur) + mb_strlen($p) > self::CHUNK) {
                $out[] = $cur;
                $cur = '';
            }
            $cur = $cur === '' ? $p : $cur . "\n\n" . $p;
        }
        if ($cur !== '') {
            $out[] = $cur;
        }
        return $out;
    }

    /** Minusculas, sin tildes, sin palabras vacias, con un recorte simple de plurales. */
    public static function tokens(string $text): array
    {
        $t = mb_strtolower($text, 'UTF-8');
        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $words = preg_split('/[^a-z0-9]+/', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        static $stop = null;
        $stop ??= array_flip(self::STOP);
        $out = [];
        foreach ($words as $w) {
            if (isset($stop[$w]) || (strlen($w) < 2 && !ctype_digit($w))) {
                continue;
            }
            if (strlen($w) > 4 && str_ends_with($w, 'es')) {
                $w = substr($w, 0, -2);
            } elseif (strlen($w) > 3 && str_ends_with($w, 's')) {
                $w = substr($w, 0, -1);
            }
            $out[] = $w;
        }
        return $out;
    }
}
