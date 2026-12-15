<?php
declare(strict_types=1);

/**
 * Borra conversaciones (por ejemplo las de prueba antes de empezar a atender).
 *
 *   php bin/clean-chats.php --all                      todas las conversaciones, mensajes, notas y archivos
 *   php bin/clean-chats.php --phone=5492302123456      solo las de ese numero
 *   php bin/clean-chats.php --before=2026-12-01        las que no tienen mensajes desde esa fecha
 *
 * Opciones:
 *   --contacts   tambien borra los contactos (se pierde la asociacion telefono -> cliente de Gestion Real)
 *   --yes        no pide confirmacion
 *
 * Sin --yes muestra cuanto se va a borrar y pide escribir BORRAR. No se puede deshacer.
 * No toca operadores, departamentos, etiquetas, respuestas rapidas, base de conocimiento ni cortes.
 */
require __DIR__ . '/../src/bootstrap.php';

use Chat\Core\Db;
use Chat\Core\Phone;
use Chat\Services\MediaStore;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$opt = getopt('', ['all', 'phone:', 'before:', 'contacts', 'yes']);
$where = null;
$params = [];
if (isset($opt['all'])) {
    $where = '1 = 1';
} elseif (!empty($opt['phone'])) {
    $where = 'ct.phone = ?';
    $params = [Phone::digits((string) $opt['phone'])];
} elseif (!empty($opt['before'])) {
    $d = date_create_immutable((string) $opt['before'], new DateTimeZone('America/Argentina/Buenos_Aires'));
    if (!$d) {
        fwrite(STDERR, "Fecha invalida. Usa el formato AAAA-MM-DD.\n");
        exit(1);
    }
    $where = '(c.last_message_at IS NULL OR c.last_message_at < ?)';
    $params = [$d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
} else {
    fwrite(STDERR, "Uso:\n  php bin/clean-chats.php --all\n  php bin/clean-chats.php --phone=5492302123456\n  php bin/clean-chats.php --before=2026-12-01\nOpciones: --contacts (borra tambien los contactos), --yes (sin confirmar)\n");
    exit(1);
}
$withContacts = isset($opt['contacts']);

$convs = Db::all("SELECT c.id, c.contact_id FROM conversations c JOIN contacts ct ON ct.id = c.contact_id WHERE $where", $params);
$ids = array_map(static fn ($r) => (int) $r['id'], $convs);
$contactIds = array_values(array_unique(array_map(static fn ($r) => (int) $r['contact_id'], $convs)));
if (!$ids) {
    if ($withContacts && isset($opt['all'])) {
        $n = Db::exec('DELETE FROM contacts WHERE id NOT IN (SELECT contact_id FROM conversations)');
        echo "No hay conversaciones. Contactos borrados: $n.\n";
        exit(0);
    }
    echo "No hay conversaciones que coincidan.\n";
    exit(0);
}
$in = implode(',', $ids);
$msgs = (int) Db::val("SELECT COUNT(*) FROM messages WHERE conversation_id IN ($in)");
$files = (int) Db::val("SELECT COUNT(*) FROM messages WHERE conversation_id IN ($in) AND media_path IS NOT NULL");

echo "Se van a borrar: " . count($ids) . " conversaciones, $msgs mensajes ($files con archivo)"
    . ($withContacts ? ' y ' . count($contactIds) . ' contactos (se pierde la asociacion con Gestion Real)' : ' (los contactos y su asociacion con Gestion Real se conservan)') . ".\n";
echo "No se puede deshacer.\n";
if (!isset($opt['yes'])) {
    echo "Escribi BORRAR para continuar: ";
    if (trim((string) fgets(STDIN)) !== 'BORRAR') {
        echo "Cancelado.\n";
        exit(0);
    }
}

$done = 0;
foreach (array_chunk($ids, 200) as $chunk) {
    $c = implode(',', $chunk);
    // Archivos adjuntos (en la base o en el disco)
    foreach (Db::all("SELECT media_path FROM messages WHERE conversation_id IN ($c) AND media_path IS NOT NULL") as $m) {
        $p = (string) $m['media_path'];
        if (str_starts_with($p, 'db:')) {
            Db::exec('DELETE FROM media_chunks WHERE media_key = ?', [substr($p, 3)]);
        } elseif (($abs = MediaStore::resolve($p)) !== null && is_file($abs)) {
            @unlink($abs);
        }
    }
    // Se borra explicitamente cada tabla (por si la base no aplica ON DELETE CASCADE, como algunas TiDB)
    Db::exec("DELETE FROM conversation_tags WHERE conversation_id IN ($c)");
    Db::exec("DELETE FROM internal_notes WHERE conversation_id IN ($c)");
    Db::exec("UPDATE messages SET quoted_message_id = NULL WHERE quoted_message_id IN (SELECT id FROM (SELECT id FROM messages WHERE conversation_id IN ($c)) x)");
    do { $n = Db::exec("DELETE FROM messages WHERE conversation_id IN ($c) LIMIT 2000"); } while ($n > 0);
    try { Db::exec("DELETE FROM ai_log WHERE conversation_id IN ($c)"); } catch (\Throwable $e) { /* sin IA */ }
    Db::exec("DELETE FROM conversations WHERE id IN ($c)");
    $done += count($chunk);
}
if ($withContacts && $contactIds) {
    foreach (array_chunk($contactIds, 500) as $chunk) {
        Db::exec('DELETE FROM contacts WHERE id IN (' . implode(',', $chunk) . ') AND id NOT IN (SELECT contact_id FROM conversations)');
    }
}
if (isset($opt['all'])) {
    Db::exec("DELETE FROM webhook_events WHERE status IN ('processed','ignored')");
}
echo "Listo: $done conversaciones borradas.\n";
