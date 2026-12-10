<?php
/* NoteLink API. index.html talks to this file with fetch(). Every answer is JSON.
   Passwords are stored with password_hash() and checked with password_verify(). */
require __DIR__ . '/config.php';

ini_set('display_errors', '0');   // PHP errors go to the Apache error log, so the JSON never breaks
ini_set('log_errors', '1');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function fail($msg, $code = 400) { out(['error' => $msg], $code); }
set_exception_handler(function ($e) {
    error_log('NoteLink: ' . $e);
    if ($e instanceof PDOException && in_array($e->getCode(), ['42S22', '42S02'], true))   // missing column / table
        fail('The database is out of date. Run share_update.sql (or import schema.sql) in phpMyAdmin.', 500);
    fail('Server error. Look in the hosting error log for details.', 500);
});

/* ---------- database ---------- */
function db() {
    static $pdo = null;
    if ($pdo) return $pdo;
    try {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        error_log('NoteLink DB connect: ' . $e->getMessage());
        fail('Cannot connect to the database. Check the database host, name, user and password in config.php, and that you imported schema.sql.', 500);
    }
    return $pdo;
}

/* ---------- sessions (this is what keeps you signed in) ---------- */
const KEEP_DAYS = 30;
ini_set('session.gc_maxlifetime', (string)(KEEP_DAYS * 86400));
ini_set('session.use_strict_mode', '1');
function open_session($lifetime) {
    session_name('notelink');
    session_set_cookie_params([
        'lifetime' => $lifetime, 'path' => '/', 'httponly' => true,
        'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']),
    ]);
    session_start();
}
function begin_session($uid, $user, $keep) {      // $keep = "Keep me signed in"
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    open_session($keep ? KEEP_DAYS * 86400 : 0);   // 0 = cookie disappears when the browser closes
    session_regenerate_id(true);
    $_SESSION = ['uid' => $uid, 'user' => $user];
}
function do_logout() {
    if (session_status() === PHP_SESSION_ACTIVE) { $_SESSION = []; session_destroy(); }
    setcookie('notelink', '', ['expires' => time() - 3600, 'path' => '/']);
}
function require_login() {
    if (empty($_SESSION['uid'])) fail('Please sign in again.', 401);
    return (int)$_SESSION['uid'];
}
if (isset($_COOKIE['notelink'])) open_session(0);   // only resume a session if the browser has one

/* ---------- request ---------- */
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$in = [];
if ($method === 'POST') {
    // A custom header cannot be sent by another website, which blocks cross-site request forgery.
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'NoteLink') fail('Bad request.', 400);
    $decoded = json_decode(file_get_contents('php://input'), true);
    if (is_array($decoded)) $in = $decoded;
}

/* ---------- helpers ---------- */
function valid_id($id) { return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,16}$/', $id) === 1; }

/* Titles written as [[Title]] in a text (same rule as the page: trimmed, lower case, no repeats). */
function link_titles($content) {
    preg_match_all('/\[\[([^\]]+)\]\]/u', (string)$content, $m);
    $out = [];
    foreach ($m[1] as $t) { $t = mb_strtolower(preg_replace('/^\s+|\s+$/u', '', $t)); if ($t !== '') $out[$t] = true; }
    return array_slice(array_keys($out), 0, 50);
}
/* The owner's notes (not in the trash) whose titles are in $titles. */
function linked_rows($uid, $titles) {
    if (!$titles) return [];
    $in = implode(',', array_fill(0, count($titles), '?'));
    $st = db()->prepare("SELECT title, content, t FROM notes WHERE user_id = ? AND deleted_at IS NULL AND LOWER(title) IN ($in) ORDER BY pk");
    $st->execute(array_merge([$uid], $titles));
    return $st->fetchAll();
}

function load_data($uid) {
    $pdo = db();
    $st = $pdo->prepare('SELECT id, name FROM folders WHERE user_id = ? ORDER BY pk');
    $st->execute([$uid]);
    $folders = $st->fetchAll();
    $st = $pdo->prepare('SELECT id, title, folder_id AS folder, content, t, deleted_at AS del FROM notes WHERE user_id = ? ORDER BY pk');
    $st->execute([$uid]);
    $notes = $st->fetchAll();
    foreach ($notes as &$n) {
        $n['t']   = (int)$n['t'];
        $n['del'] = $n['del'] === null ? null : (int)$n['del'];
    }
    unset($n);
    $st = $pdo->prepare('SELECT id, share_token, share_linked FROM notes WHERE user_id = ? AND share_token IS NOT NULL');
    $st->execute([$uid]);
    $shares = []; $linked = [];
    foreach ($st->fetchAll() as $r) {
        $shares[$r['id']] = $r['share_token'];                       // note id => secret share code
        if ((int)$r['share_linked']) $linked[$r['id']] = true;       // note id => "linked notes are shared too"
    }
    return ['folders' => $folders, 'notes' => $notes, 'shares' => (object)$shares, 'shareLinked' => (object)$linked];
}

function seed_user($uid) {   // two starter notes for a new account
    $pdo = db(); $now = (int)(microtime(true) * 1000);
    $pdo->prepare('INSERT INTO folders (user_id, id, name) VALUES (?,?,?)')->execute([$uid, 'f1', 'Ideas']);
    $ins = $pdo->prepare('INSERT INTO notes (user_id, id, title, folder_id, content, t) VALUES (?,?,?,?,?,?)');
    $welcome = <<<'MD'
# Welcome to NoteLink 👋

A quick guide. Click in the editor and try things. The preview updates as you type.

## 1. Headlines

Start a line with `#`, then a space. More `#` means a smaller headline.

```
# Big headline
## Medium headline
### Small headline
```

## 2. Bold, italic and code

```
**bold**   *italic*   `code`
```

Result: **bold**, *italic*, `code`

## 3. Lists and quotes

```
- Bullet item
- Another item

1. First step
2. Second step

> A quote
```

Result:

- Bullet item
- Another item

> A quote

## 4. Link to another note

Type two square brackets and pick a note from the list. Click a link to open the note.

```
[[Ideas Home]]
```

Try it: [[Ideas Home]]

- If the note does not exist yet, click the link and NoteLink creates it.
- Open a note and look at **Backlinks** at the bottom. It shows which notes link to it.
- If you rename a note, the links to it update by themselves.

## 5. Website links

Put the text in square brackets and the web address in round brackets. The address must start with https://

```
[Wikipedia](https://www.wikipedia.org)
```

Result: [Wikipedia](https://www.wikipedia.org)

## 6. Tags

Type a # right before a word. No space. Click a tag to find all notes that use it.

```
#starter
```

This note has the tag #starter. Open the **Tags** tab on the left to see all your tags.

## 7. Images

Click **🖼 Image** above the note. You can also paste a screenshot or drop an image file into the editor.

## 8. Folders, search and trash

- **+ Folder** makes a folder. Use ✎ to rename it and ✕ to delete it. Notes inside are not deleted. They move to "No folder".
- Use the **Search** box to find words, titles or tags.
- **🗑 Trash** moves a note to the Trash tab. You can restore it there.
- **🕸 Graph** shows how your notes link together.
- **Edit**, **Split** and **Read** change how the editor looks.

You are ready. Edit this note, or make a new one with **+ Note**. 🚀
MD;
    $ins->execute([$uid, 'n1', 'Welcome', null, $welcome, $now]);
    $ins->execute([$uid, 'n2', 'Ideas Home', 'f1',
        "# Ideas Home\n\nA place for ideas. Go back to [[Welcome]].\n\n#ideas\n", $now]);
}

const MAX_IMAGE   = 5 * 1024 * 1024;    // biggest single image
const IMAGE_QUOTA = 50 * 1024 * 1024;   // total images per user
function upload_dir() {
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $ht = $dir . '/.htaccess';          // blocks direct links; images are only served by the "img" action below
    if (!file_exists($ht)) file_put_contents($ht, "Require all denied\n");
    return $dir;
}

/* ---------- actions ---------- */
switch ($action) {

case 'me':   // called when the page opens: am I already signed in? If yes, also send my notes
    if ($method !== 'GET') fail('Use GET.', 405);
    if (empty($_SESSION['uid'])) out(['user' => null]);
    $st = db()->prepare('SELECT username FROM users WHERE id = ?');
    $st->execute([$_SESSION['uid']]);
    $name = $st->fetchColumn();
    if ($name === false) { do_logout(); out(['user' => null]); }
    out(['user' => $name, 'data' => load_data((int)$_SESSION['uid'])]);

case 'signup':
    if ($method !== 'POST') fail('Use POST.', 405);
    $u = strtolower(trim((string)($in['username'] ?? '')));
    $p = (string)($in['password'] ?? '');
    if (!preg_match('/^[a-z0-9_.-]{3,30}$/', $u)) fail('Username must be 3 to 30 characters: letters, numbers, dot, dash or underscore.');
    if (strlen($p) < 6)  fail('Password needs at least 6 characters.');
    if (strlen($p) > 72) fail('Password can be at most 72 characters.');
    $pdo = db(); $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO users (username, password_hash) VALUES (?,?)')
            ->execute([$u, password_hash($p, PASSWORD_DEFAULT)]);
        $uid = (int)$pdo->lastInsertId();
        seed_user($uid);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e->getCode() === '23000') fail('That username is already taken.', 409);
        throw $e;
    }
    begin_session($uid, $u, !empty($in['keep']));
    out(['user' => $u, 'data' => load_data($uid)]);

case 'login':
    if ($method !== 'POST') fail('Use POST.', 405);
    $u = strtolower(trim((string)($in['username'] ?? '')));
    $p = (string)($in['password'] ?? '');
    $st = db()->prepare('SELECT id, username, password_hash FROM users WHERE username = ?');
    $st->execute([$u]);
    $row = $st->fetch();
    if (!$row || !password_verify($p, $row['password_hash'])) {
        usleep(400000);   // small delay makes password guessing slower
        fail('Wrong username or password.', 401);
    }
    begin_session((int)$row['id'], $row['username'], !empty($in['keep']));
    out(['user' => $row['username'], 'data' => load_data((int)$row['id'])]);

case 'logout':
    if ($method !== 'POST') fail('Use POST.', 405);
    do_logout();
    out(['ok' => true]);

case 'sync':   // the page sends only what changed: new/edited folders and notes, and deleted notes
    if ($method !== 'POST') fail('Use POST.', 405);
    $uid = require_login();
    $folders = is_array($in['folders'] ?? null) ? $in['folders'] : [];
    $notes   = is_array($in['notes'] ?? null) ? $in['notes'] : [];
    $delete  = is_array($in['deleteNotes'] ?? null) ? $in['deleteNotes'] : [];
    $delFold = is_array($in['deleteFolders'] ?? null) ? $in['deleteFolders'] : [];
    $pdo = db(); $pdo->beginTransaction();
    try {
        $up = $pdo->prepare('INSERT INTO folders (user_id, id, name) VALUES (?,?,?) ON DUPLICATE KEY UPDATE name = VALUES(name)');
        foreach ($folders as $f) {
            if (!is_array($f) || !valid_id($f['id'] ?? null)) continue;
            $name = mb_substr(trim((string)($f['name'] ?? '')), 0, 100);
            if ($name === '') continue;
            $up->execute([$uid, $f['id'], $name]);
        }
        $st = $pdo->prepare('SELECT id FROM folders WHERE user_id = ?');
        $st->execute([$uid]);
        $known = array_flip($st->fetchAll(PDO::FETCH_COLUMN));

        $up = $pdo->prepare('INSERT INTO notes (user_id, id, title, folder_id, content, t, deleted_at) VALUES (?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE title = VALUES(title), folder_id = VALUES(folder_id), content = VALUES(content), t = VALUES(t), deleted_at = VALUES(deleted_at)');
        foreach ($notes as $n) {
            if (!is_array($n) || !valid_id($n['id'] ?? null)) continue;
            $content = (string)($n['content'] ?? '');
            if (strlen($content) > 1000000) { $pdo->rollBack(); fail('That note is too large (limit about 1 MB).', 413); }
            $folder = $n['folder'] ?? null;
            if (!is_string($folder) || !isset($known[$folder])) $folder = null;   // folder must be the user's own
            $trashed = isset($n['del']) && is_numeric($n['del']) ? max(1, (int)$n['del']) : null;   // null = not in trash
            $up->execute([$uid, $n['id'], mb_substr((string)($n['title'] ?? ''), 0, 255), $folder, $content, max(0, (int)($n['t'] ?? 0)), $trashed]);
        }
        $del = $pdo->prepare('DELETE FROM notes WHERE user_id = ? AND id = ?');
        foreach ($delete as $id) if (valid_id($id)) $del->execute([$uid, $id]);
        // Deleting a folder never deletes notes: any note still inside moves to "No folder".
        $free = $pdo->prepare('UPDATE notes SET folder_id = NULL WHERE user_id = ? AND folder_id = ?');
        $rmF  = $pdo->prepare('DELETE FROM folders WHERE user_id = ? AND id = ?');
        foreach ($delFold as $id) if (valid_id($id)) { $free->execute([$uid, $id]); $rmF->execute([$uid, $id]); }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    out(['ok' => true]);

case 'upload':   // one image per request, sent as a normal form upload
    if ($method !== 'POST') fail('Use POST.', 405);
    $uid = require_login();
    if (empty($_FILES['file'])) fail('No file arrived. It may be bigger than upload_max_filesize or post_max_size in php.ini.', 413);
    $file = $_FILES['file'];
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE)
        fail('That image is bigger than the server allows (upload_max_filesize in php.ini).', 413);
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) fail('The upload failed. Please try again.');
    if ($file['size'] > MAX_IMAGE) fail('Image is too big (max 5 MB).', 413);
    // Look at the real file contents, not the file name or the type the browser claims.
    $info  = @getimagesize($file['tmp_name']);
    $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    if (!$info || !isset($types[$info['mime']])) fail('Only JPG, PNG, GIF or WebP images are allowed.', 415);
    $st = db()->prepare('SELECT COALESCE(SUM(size), 0) FROM images WHERE user_id = ?');
    $st->execute([$uid]);
    if ((int)$st->fetchColumn() + (int)$file['size'] > IMAGE_QUOTA)
        fail('Your image storage is full (50 MB). Open the Trash tab and use "Remove unused images".', 413);
    $name = bin2hex(random_bytes(16)) . '.' . $types[$info['mime']];   // random name, never the original
    $path = upload_dir() . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $path)) fail('Could not save the image on the server.', 500);
    try {
        db()->prepare('INSERT INTO images (user_id, file, original_name, mime, size) VALUES (?,?,?,?,?)')
            ->execute([$uid, $name, mb_substr(basename((string)$file['name']), 0, 255), $info['mime'], (int)$file['size']]);
    } catch (Throwable $e) { @unlink($path); throw $e; }
    out(['url' => 'api.php?action=img&f=' . $name]);

case 'share':    // turn the share link of one note on or off
    if ($method !== 'POST') fail('Use POST.', 405);
    $uid = require_login();
    $id = $in['id'] ?? null;
    if (!valid_id($id)) fail('Bad request.');
    $pdo = db();
    $st = $pdo->prepare('SELECT share_token, share_linked FROM notes WHERE user_id = ? AND id = ?');
    $st->execute([$uid, $id]);
    $row = $st->fetch();
    if (!$row) fail('Note not found. Wait a moment for it to save, then try again.', 404);
    if (empty($in['on'])) {
        $pdo->prepare('UPDATE notes SET share_token = NULL, share_linked = 0 WHERE user_id = ? AND id = ?')->execute([$uid, $id]);
        out(['token' => null, 'linked' => false]);
    }
    $token  = $row['share_token'] ?: bin2hex(random_bytes(16));   // 32 random characters, cannot be guessed
    $linked = array_key_exists('linked', $in) ? (empty($in['linked']) ? 0 : 1) : (int)$row['share_linked'];
    $pdo->prepare('UPDATE notes SET share_token = ?, share_linked = ? WHERE user_id = ? AND id = ?')->execute([$token, $linked, $uid, $id]);
    out(['token' => $token, 'linked' => (bool)$linked]);

case 'shared':   // read one shared note. No sign in needed, but the secret code is.
    if ($method !== 'GET') fail('Use GET.', 405);
    $t = (string)($_GET['t'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $t)) fail('This link does not work.', 404);
    $st = db()->prepare('SELECT n.user_id, n.title, n.content, n.t, n.share_linked, u.username FROM notes n JOIN users u ON u.id = n.user_id
                         WHERE n.share_token = ? AND n.deleted_at IS NULL');   // a note in the trash is not shown
    $st->execute([$t]);
    $root = $st->fetch();
    if (!$root) fail('This link does not work.', 404);
    // Notes that the shared note links to. They are readable only if the owner ticked "Also share linked notes".
    $rows = $root['share_linked'] ? linked_rows((int)$root['user_id'], link_titles($root['content'])) : [];
    $open = array_map(function ($r) { return mb_strtolower($r['title']); }, $rows);
    $show = $root;
    $want = mb_strtolower(preg_replace('/^\s+|\s+$/u', '', (string)($_GET['title'] ?? '')));
    if ($want !== '') {   // the reader clicked a [[link]]: only direct links of the shared note are allowed
        $show = null;
        foreach ($rows as $r) if (mb_strtolower($r['title']) === $want) { $show = $r; break; }
        if (!$show) fail('This note is not shared.', 404);
    }
    out(['title' => $show['title'], 'content' => $show['content'], 't' => (int)$show['t'], 'author' => $root['username'],
         'open' => array_values(array_unique($open))]);

case 'img':      // shows an image to its owner, or to a reader of a shared note that uses the image
    if ($method !== 'GET') fail('Use GET.', 405);
    $name = (string)($_GET['f'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|gif|webp)$/', $name)) { http_response_code(404); exit; }
    $code = (string)($_GET['s'] ?? '');
    if ($code !== '') {
        if (!preg_match('/^[a-f0-9]{32}$/', $code)) { http_response_code(404); exit; }
        $st = db()->prepare('SELECT user_id, content, share_linked FROM notes WHERE share_token = ? AND deleted_at IS NULL');
        $st->execute([$code]);
        $note = $st->fetch();
        if (!$note) { http_response_code(404); exit; }
        $uid = (int)$note['user_id'];   // the image must belong to the note's owner
        $ok = strpos($note['content'], $name) !== false;
        if (!$ok && $note['share_linked'])   // the image may be in a linked note that is shared too
            foreach (linked_rows($uid, link_titles($note['content'])) as $r) if (strpos($r['content'], $name) !== false) { $ok = true; break; }
        if (!$ok) { http_response_code(404); exit; }
    } else {
        $uid = require_login();
    }
    $st = db()->prepare('SELECT mime FROM images WHERE user_id = ? AND file = ?');
    $st->execute([$uid, $name]);
    $mime = $st->fetchColumn();
    $path = upload_dir() . '/' . $name;
    if ($mime === false || !is_file($path)) { http_response_code(404); exit; }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');
    readfile($path);
    exit;

case 'cleanup_images':   // deletes uploaded images that no note (not even one in the trash) uses any more
    if ($method !== 'POST') fail('Use POST.', 405);
    $uid = require_login();
    $st = db()->prepare('SELECT content FROM notes WHERE user_id = ?');
    $st->execute([$uid]);
    $all = implode("\n", $st->fetchAll(PDO::FETCH_COLUMN));
    $st = db()->prepare('SELECT pk, file, size FROM images WHERE user_id = ?');
    $st->execute([$uid]);
    $drop = db()->prepare('DELETE FROM images WHERE pk = ?');
    $removed = 0; $freed = 0;
    foreach ($st->fetchAll() as $img) {
        if (strpos($all, $img['file']) !== false) continue;   // still used somewhere
        @unlink(upload_dir() . '/' . $img['file']);
        $drop->execute([$img['pk']]);
        $removed++; $freed += (int)$img['size'];
    }
    out(['removed' => $removed, 'freed' => $freed]);

default:
    fail('Unknown action.', 404);
}
