<?php
require_once 'AdminAuth.php';
require_admin();
/* -------------------------------------------------------------------------------
   CreateGame.php - add a new game (title, builds and list entries) in one pass.

   Step 1  Source   upload an .arduboy package, or enter everything by hand
   Step 2  Details  the Titles record (pre-filled from the package's info.json)
   Step 3  Builds   one build per platform (Arduboy FX / Arduboy Mini)
   Step 4  Lists    a matrix of every list for the chosen platforms
   Step 5  Review   then everything is saved in one database transaction

   Nothing is written until the final Save. Uploaded files go to GAME_DIRECTORY.
------------------------------------------------------------------------------- */

header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

if (session_status() !== PHP_SESSION_ACTIVE) session_start();

require_once 'ReadCreds.php';
require_once 'ArduboyPackage.php';
require_once 'Cart_SizeCommon.php';

const GAME_DIRECTORY = 'Action';
const PLATFORM_FX    = 1;
const PLATFORM_MINI  = 4;
const DEFAULT_LISTS  = array(1, 7);      // lists ticked by default in the matrix
const DEFAULT_SEQ    = 100;
const HIDDEN_LISTS   = array(11);              // never offered here (Arduboy FX-C)
const FIXED_CATEGORIES = array(8 => 20, 9 => 20);   // Big FX / Big Mini: every game goes in category 20
const MAX_SEQ        = 99999;
const PATH_LIMIT     = 100;              // Builds.Image / Hex / Data / Save and Titles.ArduboyFile

// Column sizes of the Titles table. Checked in bytes: the tables are latin1, so a
// multi-byte character can take more than one position.
const TITLE_LIMITS = array(
    'title' => 100, 'developer' => 50, 'version' => 10, 'website' => 100, 'source' => 100,
    'eStart' => 10, 'eEnd' => 10, 'eHash' => 10, 'description' => 1000,
);
const FIELD_LABELS = array(
    'id' => 'ID', 'title' => 'Title', 'developer' => 'Developer', 'version' => 'Version',
    'website' => 'Website', 'source' => 'Source', 'eStart' => 'EEPROM start',
    'eEnd' => 'EEPROM end', 'eHash' => 'EEPROM hash', 'description' => 'Description',
);

$platformNames = array(PLATFORM_FX => 'Arduboy FX', PLATFORM_MINI => 'Arduboy Mini');

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

function respond($payload) {
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit();
}

function fail($step, $field, $message) {
    return array('step' => $step, 'field' => $field, 'message' => $message);
}

// Uploads bigger than post_max_size arrive with an empty $_POST.
if ($isPost && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    respond(array('ok' => false, 'errors' => array(fail(5, '', 'The upload is larger than the server allows (post_max_size = ' . ini_get('post_max_size') . ').'))));
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $hostname = $username = $password = $databasename = '';
    readCreds($hostname, $username, $password, $databasename);
    $conn = new mysqli($hostname, $username, $password, $databasename);
} catch (mysqli_sql_exception $e) {
    if ($isPost) respond(array('ok' => false, 'errors' => array(fail(5, '', 'Database connection failed: ' . $e->getMessage()))));
    die('Database connection failed: ' . htmlspecialchars($e->getMessage()));
}

// ---------------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------------

function post_text($key) {
    return isset($_POST[$key]) && is_string($_POST[$key]) ? trim($_POST[$key]) : '';
}

// Same storage format as CreateTitle: line breaks as <br/>, and no ';' or '"' (they break the game lists).
function clean_description($text) {
    $text = str_replace(array("\r\n", "\r", "\n"), '<br/>', $text);
    return str_replace(array(';', '"'), array(',', "'"), $text);
}

function valid_url($url) {
    return (bool)preg_match('~^(https?|ftp)://[^\s"<>]+$~i', $url) && filter_var($url, FILTER_VALIDATE_URL) !== false;
}

// True when the text is a readable Intel .hex with at least one data record.
function is_valid_hex($text) {
    $program = size_parse_hex($text);
    return $program !== false && strlen($program) > 0;
}

function safe_file_name($name) {
    return (bool)preg_match('/^[A-Za-z0-9._() -]+$/', $name);
}

// Validates one uploaded file. Returns array(tmp, name, target, label) or null.
function take_upload($field, $ext, $required, $label, $step, &$errors) {
    if (!isset($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) {
        if ($required) $errors[] = fail($step, $field, $label . ' is required.');
        return null;
    }
    $file = $_FILES[$field];
    $name = basename($file['name']);
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $why = in_array($file['error'], array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE))
             ? 'it is larger than upload_max_filesize (' . ini_get('upload_max_filesize') . ')'
             : 'error ' . $file['error'];
        $errors[] = fail($step, $field, $label . ': upload of ' . $name . ' failed - ' . $why . '.');
        return null;
    }
    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== $ext) {
        $errors[] = fail($step, $field, $label . ' must be a .' . $ext . ' file.');
        return null;
    }
    if (!safe_file_name($name)) {
        $errors[] = fail($step, $field, $label . ': "' . $name . '" - file names may only contain letters, numbers, spaces, . _ - ( )');
        return null;
    }
    $target = GAME_DIRECTORY . '/' . $name;
    if (strlen($target) > PATH_LIMIT) {
        $errors[] = fail($step, $field, $label . ': the path ' . $target . ' is longer than ' . PATH_LIMIT . ' characters.');
        return null;
    }
    return array('tmp' => $file['tmp_name'], 'name' => $name, 'target' => $target, 'label' => $label, 'field' => $field);
}

function is_png_file($path) {
    return file_get_contents($path, false, null, 0, 8) === "\x89PNG\r\n\x1a\n";
}

// ---------------------------------------------------------------------------------
// AJAX: early warnings while the user moves through the steps
// ---------------------------------------------------------------------------------

if ($isPost && post_text('action') === 'check') {
    $out = array('idTaken' => false, 'titleMatches' => array(), 'existing' => array());

    $id = post_text('id');
    if (ctype_digit($id)) {
        $id = (int)$id;
        $stmt = $conn->prepare('SELECT Title FROM Titles WHERE ID = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->bind_result($existingTitle);
        if ($stmt->fetch()) $out['idTaken'] = $existingTitle;
        $stmt->close();
    }

    $title = post_text('title');
    if ($title !== '') {
        $stmt = $conn->prepare('SELECT ID, Title FROM Titles WHERE LOWER(Title) = LOWER(?) ORDER BY ID LIMIT 5');
        $stmt->bind_param('s', $title);
        $stmt->execute();
        $stmt->bind_result($matchId, $matchTitle);
        while ($stmt->fetch()) $out['titleMatches'][] = array('id' => $matchId, 'title' => $matchTitle);
        $stmt->close();
    }

    if (isset($_POST['files']) && is_array($_POST['files'])) {
        foreach ($_POST['files'] as $name) {
            $name = basename((string)$name);
            if ($name !== '' && file_exists(GAME_DIRECTORY . '/' . $name)) $out['existing'][] = GAME_DIRECTORY . '/' . $name;
        }
    }
    respond($out);
}

// ---------------------------------------------------------------------------------
// Lookups (used by the save and by the page)
// ---------------------------------------------------------------------------------

$lists = array();
$result = $conn->query('SELECT ID, ListName, Filename, PlatformID FROM Lists WHERE PlatformID IN (' . PLATFORM_FX . ',' . PLATFORM_MINI . ')' .
                       ' AND ID NOT IN (' . implode(',', array_map('intval', HIDDEN_LISTS)) . ') ORDER BY PlatformID, ID');
while ($row = $result->fetch_assoc()) {
    $lists[(int)$row['ID']] = array('id' => (int)$row['ID'], 'name' => $row['ListName'], 'file' => $row['Filename'], 'platform' => (int)$row['PlatformID'],
                                    'categories' => array(), 'fixedCategory' => isset(FIXED_CATEGORIES[(int)$row['ID']]) ? FIXED_CATEGORIES[(int)$row['ID']] : null);
}
$result = $conn->query('SELECT ListID, ID, Description FROM Categories WHERE ID > 0 ORDER BY ListID, ID');
while ($row = $result->fetch_assoc()) {
    if (isset($lists[(int)$row['ListID']])) $lists[(int)$row['ListID']]['categories'][] = array('id' => (int)$row['ID'], 'name' => $row['Description']);
}

// ---------------------------------------------------------------------------------
// AJAX: save everything
// ---------------------------------------------------------------------------------

if ($isPost && post_text('action') === 'save') {
    $errors = array();

    // ---- Step 2: title fields ----
    $f = array();
    foreach (array_keys(TITLE_LIMITS) as $key) $f[$key] = post_text($key);
    $f['description'] = clean_description($f['description']);

    $idText = post_text('id');
    $titleId = ctype_digit($idText) ? (int)$idText : 0;
    if ($titleId <= 0 || $titleId > 2147483647) $errors[] = fail(2, 'id', 'ID must be a whole number greater than 0.');

    foreach (array('title', 'developer', 'version') as $key) {
        if ($f[$key] === '') $errors[] = fail(2, $key, FIELD_LABELS[$key] . ' is required.');
    }
    foreach (TITLE_LIMITS as $key => $limit) {
        if (strlen($f[$key]) > $limit) $errors[] = fail(2, $key, FIELD_LABELS[$key] . ' is ' . strlen($f[$key]) . ' characters long; the maximum is ' . $limit . '.');
    }
    foreach (array('website', 'source') as $key) {
        if ($f[$key] !== '' && !valid_url($f[$key])) $errors[] = fail(2, $key, FIELD_LABELS[$key] . ' is not a valid URL.');
    }
    foreach (array('eStart', 'eEnd') as $key) {
        if ($f[$key] !== '' && strtolower($f[$key]) !== 'na' && !ctype_digit($f[$key])) $errors[] = fail(2, $key, FIELD_LABELS[$key] . ' must be blank, a number or na.');
    }
    if (!in_array(strtolower($f['eHash']), array('', '0', '1', 'na'), true)) $errors[] = fail(2, 'eHash', 'EEPROM hash must be blank, 0, 1 or na.');

    if ($titleId > 0) {
        $stmt = $conn->prepare('SELECT Title FROM Titles WHERE ID = ?');
        $stmt->bind_param('i', $titleId);
        $stmt->execute();
        $stmt->bind_result($existingTitle);
        if ($stmt->fetch()) $errors[] = fail(2, 'id', 'ID ' . $titleId . ' is already used by "' . $existingTitle . '".');
        $stmt->close();
    }

    // ---- Step 3: builds ----
    $mode = post_text('mode');
    $builds = array();       // platform => array(image, hex, data, save)
    $moves = array();        // uploads to move into GAME_DIRECTORY
    $arduboyFile = null;

    if ($mode === 'package') {
        $pkg = take_upload('arduboy_file', 'arduboy', true, '.arduboy package', 1, $errors);
        if ($pkg) {
            $info = arduboy_read_info($pkg['tmp']);
            if (!is_array($info) || empty($info['binaries']) || !is_array($info['binaries'])) {
                $errors[] = fail(1, 'arduboy_file', $pkg['name'] . ' is not a valid .arduboy file (no readable info.json with binaries).');
            } else {
                $platforms = array();
                foreach ($info['binaries'] as $binary) {
                    $device = strtolower(isset($binary['device']) && is_string($binary['device']) ? $binary['device'] : 'ArduboyFX');
                    if ($device === 'arduboy' || $device === 'arduboyfx') $platforms[PLATFORM_FX] = true;
                    elseif ($device === 'arduboymini') $platforms[PLATFORM_MINI] = true;
                }
                ksort($platforms);
                if (!$platforms) $errors[] = fail(1, 'arduboy_file', $pkg['name'] . ' has no Arduboy, ArduboyFX or ArduboyMini binaries.');

                $loaded = arduboy_load($pkg['tmp'], 'ArduboyFX');
                if (is_string($loaded)) {
                    $errors[] = fail(1, 'arduboy_file', $loaded);
                } else {
                    if (!is_valid_hex($loaded['hex'])) $errors[] = fail(1, 'arduboy_file', 'The .hex inside ' . $pkg['name'] . ' could not be read.');
                }

                $moves[] = $pkg;
                $arduboyFile = $pkg['target'];

                // One cart image per platform, named after the package
                $base = pathinfo($pkg['name'], PATHINFO_FILENAME);
                $firstImage = null;
                foreach (array_keys($platforms) as $p) {
                    $img = take_upload('image_' . $p, 'png', true, 'Cart image for ' . $platformNames[$p], 3, $errors);
                    if (!$img) continue;
                    if (!is_png_file($img['tmp'])) { $errors[] = fail(3, 'image_' . $p, $img['label'] . ' is not a PNG image.'); continue; }

                    if ($firstImage && md5_file($firstImage['tmp']) === md5_file($img['tmp'])) {
                        $imagePath = $firstImage['target'];             // same picture: share the file
                    } else {
                        $suffix = $firstImage ? ($p == PLATFORM_MINI ? '_Mini' : '_FX') : '';
                        $img['target'] = GAME_DIRECTORY . '/' . $base . $suffix . '.png';
                        if (strlen($img['target']) > PATH_LIMIT) $errors[] = fail(3, 'image_' . $p, 'The path ' . $img['target'] . ' is longer than ' . PATH_LIMIT . ' characters - rename the .arduboy file.');
                        $moves[] = $img;
                        if (!$firstImage) $firstImage = $img;
                        $imagePath = $img['target'];
                    }
                    $builds[$p] = array('image' => $imagePath, 'hex' => '', 'data' => '', 'save' => '');
                }
            }
        }
    } elseif ($mode === 'manual') {
        $primary = post_text('primary_platform');
        if (!in_array($primary, array('1', '4', 'both'), true)) $errors[] = fail(3, 'primary_platform', 'Choose the platform the .hex is for.');

        $hex  = take_upload('hex_main', 'hex', true,  'The .hex file', 3, $errors);
        $png  = take_upload('png_main', 'png', true,  'The cart image', 3, $errors);
        $data = take_upload('data_bin', 'bin', false, 'The FX data .bin', 3, $errors);
        $save = take_upload('save_bin', 'bin', false, 'The FX save .bin', 3, $errors);
        if ($png && !is_png_file($png['tmp'])) $errors[] = fail(3, 'png_main', 'The cart image is not a PNG image.');
        if ($hex && !is_valid_hex(file_get_contents($hex['tmp']))) $errors[] = fail(3, 'hex_main', $hex['name'] . ' is not a valid Intel .hex file.');
        if (($data || $save) && $primary === 'both') {
            $errors[] = fail(3, 'primary_platform', 'With FX data or save files the .hex is device specific - choose Arduboy FX or Arduboy Mini, then add a second .hex for the other platform if you have one.');
        }

        $hexAlt = $pngAlt = null;
        $altPlatform = $primary === '1' ? PLATFORM_MINI : PLATFORM_FX;
        if ($primary !== 'both' && post_text('alt_enabled') === '1') {
            $hexAlt = take_upload('hex_alt', 'hex', true,  'The ' . $platformNames[$altPlatform] . ' .hex file', 3, $errors);
            $pngAlt = take_upload('png_alt', 'png', false, 'The ' . $platformNames[$altPlatform] . ' cart image', 3, $errors);
            if ($pngAlt && !is_png_file($pngAlt['tmp'])) $errors[] = fail(3, 'png_alt', $pngAlt['label'] . ' is not a PNG image.');
            if ($hexAlt && !is_valid_hex(file_get_contents($hexAlt['tmp']))) $errors[] = fail(3, 'hex_alt', $hexAlt['name'] . ' is not a valid Intel .hex file.');
        }

        // The same cart image for both builds is fine: store it once
        if ($pngAlt && $png && $pngAlt['target'] === $png['target'] && md5_file($pngAlt['tmp']) === md5_file($png['tmp'])) $pngAlt = null;

        foreach (array($hex, $png, $data, $save, $hexAlt, $pngAlt) as $upload) if ($upload) $moves[] = $upload;

        if ($hex && $png) {
            $mainBuild = array('image' => $png['target'], 'hex' => $hex['target'],
                               'data' => $data ? $data['target'] : '', 'save' => $save ? $save['target'] : '');
            if ($primary === 'both') {
                $builds[PLATFORM_FX] = $mainBuild;
                $builds[PLATFORM_MINI] = $mainBuild;
            } elseif ($primary !== '') {
                $builds[(int)$primary] = $mainBuild;
                if ($hexAlt) {
                    $builds[$altPlatform] = array('image' => $pngAlt ? $pngAlt['target'] : $png['target'], 'hex' => $hexAlt['target'],
                                                  'data' => $mainBuild['data'], 'save' => $mainBuild['save']);
                }
            }
            ksort($builds);
        }
    } else {
        $errors[] = fail(1, '', 'Choose whether to upload an .arduboy package or enter the details manually.');
    }

    // Two uploads must not land on the same file, and existing files are never overwritten
    $targets = array();
    foreach ($moves as $m) {
        if (isset($targets[$m['target']])) {
            $errors[] = fail(3, $m['field'], $m['label'] . ' and ' . $targets[$m['target']] . ' would both be saved as ' . $m['target'] . ' - rename one of them.');
        } else {
            $targets[$m['target']] = $m['label'];
            if (file_exists($m['target'])) $errors[] = fail($m['field'] === 'arduboy_file' ? 1 : 3, $m['field'], $m['target'] . ' already exists on the server - rename the file if it is a different game.');
        }
    }

    // ---- Step 4: list entries ----
    $entries = array();
    $requested = json_decode(isset($_POST['lists']) ? (string)$_POST['lists'] : '[]', true);
    if (!is_array($requested)) {
        $errors[] = fail(4, '', 'The list entries could not be read.');
        $requested = array();
    }
    foreach ($requested as $entry) {
        $listId = isset($entry['listId']) ? (int)$entry['listId'] : 0;
        $categoryId = isset($entry['categoryId']) ? (int)$entry['categoryId'] : 0;
        if (isset(FIXED_CATEGORIES[$listId])) $categoryId = FIXED_CATEGORIES[$listId];
        $seq = isset($entry['seq']) ? $entry['seq'] : '';
        if (!isset($lists[$listId])) { $errors[] = fail(4, '', 'Unknown list ' . $listId . '.'); continue; }
        $list = $lists[$listId];
        if (isset($entries[$listId])) { $errors[] = fail(4, 'list_' . $listId, $list['name'] . ' is listed twice.'); continue; }
        if (!isset($builds[$list['platform']])) { $errors[] = fail(4, 'list_' . $listId, $list['name'] . ' needs a build for ' . $platformNames[$list['platform']] . '.'); continue; }
        if ($list['fixedCategory'] === null && !in_array($categoryId, array_column($list['categories'], 'id'), true)) { $errors[] = fail(4, 'list_' . $listId, 'Choose a category for ' . $list['name'] . '.'); continue; }
        if (!is_numeric($seq) || (string)(int)$seq !== (string)$seq || (int)$seq < 0 || (int)$seq > MAX_SEQ) { $errors[] = fail(4, 'list_' . $listId, 'Sequence for ' . $list['name'] . ' must be a whole number from 0 to ' . MAX_SEQ . '.'); continue; }
        $entries[$listId] = array('category' => $categoryId, 'seq' => (int)$seq);
    }

    if ($errors) respond(array('ok' => false, 'errors' => $errors));

    // ---- Write: move the files, then one transaction for the database ----
    $moved = array();
    foreach ($moves as $m) {
        if (!move_uploaded_file($m['tmp'], $m['target'])) {
            foreach ($moved as $path) @unlink($path);
            respond(array('ok' => false, 'errors' => array(fail(5, '', 'Could not save ' . $m['target'] . ' on the server. Nothing was saved.'))));
        }
        $moved[] = $m['target'];
    }

    $size = 0;              // worked out below by Cart_SizeCommon, as Cart_UpdateSizes does
    $warnings = array();

    try {
        $conn->begin_transaction();

        $stmt = $conn->prepare('INSERT INTO Titles (ID, Title, Developer, Version, Website, Source, EEPROM_Start, EEPROM_End, EEPROM_Hash, Description, ArduboyFile, Likes, Size) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)');
        $stmt->bind_param('issssssssssi', $titleId, $f['title'], $f['developer'], $f['version'], $f['website'], $f['source'],
                          $f['eStart'], $f['eEnd'], $f['eHash'], $f['description'], $arduboyFile, $size);
        $stmt->execute();
        $stmt->close();

        $stmt = $conn->prepare("INSERT INTO Builds (ID, PlatformID, Image, Hex, Data, Save, URLExt) VALUES (?, ?, ?, ?, ?, ?, '')");
        foreach ($builds as $platformId => $b) {
            $stmt->bind_param('iissss', $titleId, $platformId, $b['image'], $b['hex'], $b['data'], $b['save']);
            $stmt->execute();
        }
        $stmt->close();

        $stmt = $conn->prepare("INSERT INTO List_Details (ListID, Seq, TitleID, CategoryID, AltImage) VALUES (?, ?, ?, ?, '')");
        foreach ($entries as $listId => $e) {
            $stmt->bind_param('iiii', $listId, $e['seq'], $titleId, $e['category']);
            $stmt->execute();
        }
        $stmt->close();

        // Same calculation as Cart_UpdateSizes.php, for the new ID (sees this transaction's rows)
        foreach (cart_recalculate_sizes($conn, $titleId) as $r) {
            if (isset($r['error'])) $warnings[] = 'Size could not be calculated: ' . $r['error'] . '. Run Cart_UpdateSizes.php?id=' . $titleId . ' later.';
            else $size = $r['size'];
        }

        $conn->query('UPDATE LastModified SET LastModified = now()');
        $conn->commit();
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        foreach ($moved as $path) @unlink($path);
        respond(array('ok' => false, 'errors' => array(fail(5, '', 'Database error - nothing was saved: ' . $e->getMessage()))));
    }

    $summaryBuilds = array();
    foreach ($builds as $p => $b) $summaryBuilds[] = array('platform' => $platformNames[$p]) + $b;
    $summaryLists = array();
    foreach ($entries as $listId => $e) $summaryLists[] = $lists[$listId]['name'];

    respond(array('ok' => true, 'titleId' => $titleId, 'title' => $f['title'], 'size' => $size,
                  'arduboyFile' => $arduboyFile, 'builds' => $summaryBuilds, 'lists' => $summaryLists, 'files' => $moved,
                  'warnings' => $warnings));
}

// ---------------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------------

$nextId = 1;
$result = $conn->query('SELECT coalesce(max(ID), 0) + 1 AS ID FROM Titles');
if ($row = $result->fetch_assoc()) $nextId = (int)$row['ID'];
$conn->close();

function ini_bytes($value) {
    $value = trim((string)$value);
    $n = (float)$value;
    switch (strtolower(substr($value, -1))) {
        case 'g': $n *= 1024;
        case 'm': $n *= 1024;
        case 'k': $n *= 1024;
    }
    return (int)$n;
}

$pageData = array(
    'nextId'       => $nextId,
    'directory'    => GAME_DIRECTORY,
    'limits'       => TITLE_LIMITS,
    'labels'       => FIELD_LABELS,
    'pathLimit'    => PATH_LIMIT,
    'maxSeq'       => MAX_SEQ,
    'defaultSeq'   => DEFAULT_SEQ,
    'defaultLists' => DEFAULT_LISTS,
    'platforms'    => $platformNames,
    'lists'        => array_values($lists),
    'uploadMax'    => ini_bytes(ini_get('upload_max_filesize')),
    'postMax'      => ini_bytes(ini_get('post_max_size')),
);
$L = TITLE_LIMITS;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Add a Game</title>
<script src="jszip.min.js"></script>
<style>
  :root {
    --bg: #f3f4f7; --card: #fff; --ink: #1d2433; --muted: #667085; --line: #e3e6ec;
    --accent: #d61f69; --accent-soft: #fde8f0; --accent-ink: #a3124d;
    --ok: #12805c; --ok-soft: #e3f6ee; --warn: #9a6200; --warn-soft: #fff4dc; --err: #c0262d; --err-soft: #fdeaea;
    --fx: #3657d6; --fx-soft: #e7ecfd; --mini: #8a3fd1; --mini-soft: #f2e9fc;
    --radius: 10px; --shadow: 0 1px 2px rgba(16,24,40,.06), 0 4px 16px rgba(16,24,40,.06);
  }
  * { box-sizing: border-box; }
  body { margin: 0; background: var(--bg); color: var(--ink); font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
  header.top { background: #151a26; color: #fff; padding: 14px 24px; display: flex; align-items: center; gap: 16px; }
  header.top h1 { font-size: 18px; margin: 0; font-weight: 650; letter-spacing: .2px; }
  header.top .sub { color: #a9b1c3; font-size: 13px; }
  header.top nav { margin-left: auto; font-size: 13px; }
  header.top nav a { color: #a9b1c3; text-decoration: none; margin-left: 14px; }
  header.top nav a:hover { color: #fff; }
  main { max-width: 980px; margin: 24px auto 64px; padding: 0 16px; }

  .stepper { display: flex; gap: 0; margin: 0 0 20px; padding: 0; list-style: none; counter-reset: s; }
  .stepper li { flex: 1; position: relative; text-align: center; font-size: 13px; color: var(--muted); padding-top: 38px; cursor: default; }
  .stepper li::before { counter-increment: s; content: counter(s); position: absolute; top: 0; left: 50%; transform: translateX(-50%);
    width: 30px; height: 30px; border-radius: 50%; background: #fff; border: 2px solid var(--line); line-height: 26px; font-weight: 600; z-index: 1; }
  .stepper li::after { content: ""; position: absolute; top: 14px; left: -50%; width: 100%; height: 2px; background: var(--line); }
  .stepper li:first-child::after { display: none; }
  .stepper li.done { color: var(--ink); cursor: pointer; }
  .stepper li.done::before { content: "✓"; background: var(--accent); border-color: var(--accent); color: #fff; }
  .stepper li.done::after, .stepper li.current::after { background: var(--accent); }
  .stepper li.current { color: var(--accent-ink); font-weight: 600; }
  .stepper li.current::before { border-color: var(--accent); color: var(--accent); }

  .card { background: var(--card); border-radius: var(--radius); box-shadow: var(--shadow); padding: 24px 28px; margin-bottom: 16px; }
  .card h2 { margin: 0 0 4px; font-size: 20px; }
  .card .lead { margin: 0 0 20px; color: var(--muted); }
  .card h3 { font-size: 15px; margin: 0 0 12px; display: flex; align-items: center; gap: 8px; }

  .choices { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 18px; }
  .choice { border: 2px solid var(--line); border-radius: var(--radius); padding: 18px; cursor: pointer; transition: border-color .15s, background .15s; }
  .choice:hover { border-color: #c9ceda; }
  .choice.selected { border-color: var(--accent); background: var(--accent-soft); }
  .choice strong { display: block; font-size: 15px; margin-bottom: 4px; }
  .choice span { color: var(--muted); font-size: 13px; }

  .dropzone { border: 2px dashed #c9ceda; border-radius: var(--radius); padding: 28px; text-align: center; color: var(--muted); cursor: pointer; transition: all .15s; }
  .dropzone:hover, .dropzone.over { border-color: var(--accent); background: var(--accent-soft); color: var(--accent-ink); }
  .dropzone b { color: var(--ink); }

  .grid { display: grid; grid-template-columns: repeat(6, 1fr); gap: 14px 16px; }
  .field { grid-column: span 6; }
  .field.half { grid-column: span 3; }
  .field.third { grid-column: span 2; }
  .field label { display: flex; align-items: baseline; font-size: 13px; font-weight: 600; margin-bottom: 5px; }
  .field label .req { color: var(--accent); margin-left: 2px; }
  .field label .count { margin-left: auto; font-weight: 400; color: var(--muted); font-variant-numeric: tabular-nums; }
  .field label .count.over { color: var(--err); font-weight: 600; }
  .field .hint { font-size: 12px; color: var(--muted); margin-top: 4px; }
  .field .error { font-size: 12px; color: var(--err); margin-top: 4px; display: none; }
  .field.invalid .error { display: block; }
  .field.invalid input, .field.invalid textarea, .field.invalid select { border-color: var(--err); background: #fffafa; }
  input[type=text], input[type=number], textarea, select {
    width: 100%; padding: 9px 11px; border: 1px solid #cfd4de; border-radius: 7px; font: inherit; color: inherit; background: #fff; transition: border-color .15s, box-shadow .15s; }
  input:focus, textarea:focus, select:focus { outline: none; border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-soft); }
  textarea { resize: vertical; min-height: 110px; }

  .file { display: flex; align-items: center; gap: 10px; border: 1px solid #cfd4de; border-radius: 7px; padding: 6px 6px 6px 12px; background: #fff; }
  .file .name { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--muted); font-size: 14px; }
  .file .name.set { color: var(--ink); }
  .file input[type=file] { display: none; }
  .file .clear { border: 0; background: none; color: var(--muted); cursor: pointer; font-size: 18px; line-height: 1; padding: 0 4px; display: none; }
  .file.has .clear { display: block; }

  .btn { display: inline-flex; align-items: center; gap: 6px; border: 1px solid #cfd4de; background: #fff; color: var(--ink); border-radius: 7px;
    padding: 8px 14px; font: inherit; font-weight: 600; font-size: 14px; cursor: pointer; text-decoration: none; transition: all .15s; }
  .btn:hover { background: #f6f7f9; }
  .btn.small { padding: 5px 10px; font-size: 13px; }
  .btn.primary { background: var(--accent); border-color: var(--accent); color: #fff; }
  .btn.primary:hover { background: var(--accent-ink); }
  .btn:disabled { opacity: .55; cursor: not-allowed; }
  .actions { display: flex; justify-content: space-between; align-items: center; margin-top: 8px; }

  .chip { display: inline-block; font-size: 12px; font-weight: 600; padding: 2px 9px; border-radius: 999px; white-space: nowrap; }
  .chip.p1 { background: var(--fx-soft); color: var(--fx); }
  .chip.p4 { background: var(--mini-soft); color: var(--mini); }
  .chip.grey { background: #eef0f4; color: var(--muted); }

  .notice { border-radius: 8px; padding: 10px 14px; font-size: 14px; margin: 0 0 16px; }
  .notice.info { background: #eef2fb; color: #2b3f78; }
  .notice.warn { background: var(--warn-soft); color: var(--warn); }
  .notice.err { background: var(--err-soft); color: var(--err); }
  .notice.ok { background: var(--ok-soft); color: var(--ok); }
  .notice ul { margin: 6px 0 0; padding-left: 18px; }
  .notice a { color: inherit; font-weight: 600; }

  .pkg { display: flex; gap: 18px; align-items: flex-start; border: 1px solid var(--line); border-radius: var(--radius); padding: 16px; margin-top: 16px; }
  .pkg .meta { flex: 1; }
  .pkg .meta .t { font-size: 17px; font-weight: 650; }
  .pkg .meta .a { color: var(--muted); font-size: 13px; margin-bottom: 8px; }

  .screen { width: 256px; height: 128px; image-rendering: pixelated; background: #000; border-radius: 6px; display: block; object-fit: contain; flex: none; }
  .screen.empty { display: flex; align-items: center; justify-content: center; color: #8a90a0; font-size: 12px; background: #20242e; }

  .builds { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
  .build { border: 1px solid var(--line); border-radius: var(--radius); padding: 16px; }
  .build .files { font-size: 13px; color: var(--muted); margin: 10px 0; }
  .build .files code { color: var(--ink); }

  .segmented { display: inline-flex; border: 1px solid #cfd4de; border-radius: 8px; overflow: hidden; }
  .segmented label { padding: 8px 14px; font-size: 14px; cursor: pointer; border-left: 1px solid #cfd4de; user-select: none; }
  .segmented label:first-child { border-left: 0; }
  .segmented input { display: none; }
  .segmented label:has(input:checked) { background: var(--accent); color: #fff; }
  .segmented label:has(input:disabled) { color: #b5bac6; cursor: not-allowed; background: #f6f7f9; }
  .toggle { display: flex; gap: 10px; align-items: center; font-weight: 600; cursor: pointer; }
  .toggle input { width: 17px; height: 17px; accent-color: var(--accent); }
  .sub-panel { border-left: 3px solid var(--line); padding-left: 16px; margin-top: 14px; }

  table.matrix { width: 100%; border-collapse: collapse; font-size: 14px; }
  table.matrix th { text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .5px; color: var(--muted); font-weight: 600; padding: 8px 10px; border-bottom: 1px solid var(--line); }
  table.matrix td { padding: 8px 10px; border-bottom: 1px solid var(--line); vertical-align: middle; }
  table.matrix tr.group td { background: #f7f8fa; font-weight: 650; font-size: 13px; padding: 7px 10px; }
  table.matrix tr.off td:not(:first-child) { opacity: .45; }
  table.matrix tr.bad td { background: #fff7f7; }
  table.matrix .hint { color: var(--muted); font-size: 12px; }
  table.matrix .file-name { color: var(--muted); font-size: 12px; }
  table.matrix input[type=checkbox] { width: 17px; height: 17px; accent-color: var(--accent); }
  table.matrix select { min-width: 180px; }
  table.matrix input.seq { width: 90px; }
  .bulk { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; background: #f7f8fa; border-radius: 8px; padding: 10px 12px; margin-bottom: 12px; font-size: 13px; }
  .bulk select { width: auto; min-width: 180px; }
  .bulk input { width: 90px; }

  dl.review { display: grid; grid-template-columns: 160px 1fr; gap: 6px 16px; margin: 0; font-size: 14px; }
  dl.review dt { color: var(--muted); }
  dl.review dd { margin: 0; word-break: break-word; }
  .review-section { border-top: 1px solid var(--line); padding-top: 16px; margin-top: 16px; }
  .review-section:first-of-type { border-top: 0; padding-top: 0; margin-top: 0; }
  .review-section h3 { justify-content: space-between; }
  .review-section h3 a { font-size: 13px; font-weight: 500; color: var(--accent-ink); cursor: pointer; }

  .overlay { position: fixed; inset: 0; background: rgba(21,26,38,.45); display: none; align-items: center; justify-content: center; z-index: 10; }
  .overlay.show { display: flex; }
  .overlay .box { background: #fff; border-radius: var(--radius); padding: 24px 32px; box-shadow: var(--shadow); display: flex; gap: 14px; align-items: center; font-weight: 600; }
  .spinner { width: 22px; height: 22px; border: 3px solid var(--accent-soft); border-top-color: var(--accent); border-radius: 50%; animation: spin .8s linear infinite; }
  @keyframes spin { to { transform: rotate(360deg); } }
  .success { text-align: center; padding: 36px 28px; }
  .success .tick { width: 56px; height: 56px; border-radius: 50%; background: var(--ok-soft); color: var(--ok); font-size: 30px; line-height: 56px; margin: 0 auto 12px; }
  .success .links { display: flex; gap: 10px; justify-content: center; margin-top: 20px; flex-wrap: wrap; }
  [hidden] { display: none !important; }

  @media (max-width: 720px) {
    .choices, .builds { grid-template-columns: 1fr; }
    .field.half, .field.third { grid-column: span 6; }
    .pkg { flex-direction: column; }
    .stepper li { font-size: 0; }
  }
</style>
</head>
<body>

<header class="top">
  <div>
    <h1>Add a Game</h1>
    <div class="sub">Title, builds and list entries in one go</div>
  </div>
  <nav>
    <a href="CreateTitle.php">Create Title</a>
    <a href="CreateBuild.php">Create Build</a>
    <a href="CreateListDetail.php">Create List Entry</a>
    <a href="?logout=1">Log out</a>
  </nav>
</header>

<main>
  <ol class="stepper" id="stepper">
    <li data-step="1">Source</li>
    <li data-step="2">Details</li>
    <li data-step="3">Builds</li>
    <li data-step="4">Lists</li>
    <li data-step="5">Review</li>
  </ol>

  <!-- ============ Step 1: source ============ -->
  <section class="card step" id="step-1">
    <h2>How do you want to add the game?</h2>
    <p class="lead">A <code>.arduboy</code> package fills in most of the details and creates a build for every device it contains. It is stored on the server unchanged.</p>

    <div class="choices">
      <div class="choice" data-mode="package" tabindex="0">
        <strong>Upload an .arduboy package</strong>
        <span>Details, builds and cart images are read from the package.</span>
      </div>
      <div class="choice" data-mode="manual" tabindex="0">
        <strong>Enter the details manually</strong>
        <span>Upload the .hex, optional FX .bin files and a cart image yourself.</span>
      </div>
    </div>

    <div id="packagePanel" hidden>
      <div class="dropzone" id="dropzone" tabindex="0">
        <b>Drop an .arduboy file here</b> or click to choose one
        <input type="file" id="pkgFile" accept=".arduboy" hidden>
      </div>
      <div id="pkgError" class="notice err" hidden style="margin-top:16px"></div>
      <div id="pkgSummary"></div>
    </div>

    <div class="actions">
      <span></span>
      <button class="btn primary" data-next>Next: details →</button>
    </div>
  </section>

  <!-- ============ Step 2: title details ============ -->
  <section class="card step" id="step-2" hidden>
    <h2>Game details</h2>
    <p class="lead">These go in the Titles table. Limits match the database column sizes.</p>
    <div id="titleWarning" class="notice warn" hidden></div>

    <div class="grid">
      <div class="field third" data-field="id">
        <label for="f_id"><span>ID<span class="req">*</span></span></label>
        <input type="text" id="f_id" inputmode="numeric" value="<?php echo (int)$nextId; ?>">
        <div class="hint">Next free ID is <?php echo (int)$nextId; ?>.</div>
        <div class="error"></div>
      </div>
      <div class="field" style="grid-column: span 4" data-field="title">
        <label for="f_title"><span>Title<span class="req">*</span></span><span class="count"></span></label>
        <input type="text" id="f_title" maxlength="<?php echo $L['title']; ?>">
        <div class="error"></div>
      </div>
      <div class="field half" data-field="developer">
        <label for="f_developer"><span>Developer<span class="req">*</span></span><span class="count"></span></label>
        <input type="text" id="f_developer" maxlength="<?php echo $L['developer']; ?>">
        <div class="error"></div>
      </div>
      <div class="field half" data-field="version">
        <label for="f_version"><span>Version<span class="req">*</span></span><span class="count"></span></label>
        <input type="text" id="f_version" maxlength="<?php echo $L['version']; ?>">
        <div class="error"></div>
      </div>
      <div class="field" data-field="description">
        <label for="f_description"><span>Description</span><span class="count"></span></label>
        <textarea id="f_description"></textarea>
        <div class="hint">Line breaks are stored as &lt;br/&gt; (5 characters each); <code>;</code> becomes <code>,</code> and <code>"</code> becomes <code>'</code>.</div>
        <div class="error"></div>
      </div>
      <div class="field half" data-field="website">
        <label for="f_website"><span>Website</span><span class="count"></span></label>
        <input type="text" id="f_website" maxlength="<?php echo $L['website']; ?>" placeholder="https://community.arduboy.com/t/…">
        <div class="error"></div>
      </div>
      <div class="field half" data-field="source">
        <label for="f_source"><span>Source</span><span class="count"></span></label>
        <input type="text" id="f_source" maxlength="<?php echo $L['source']; ?>" placeholder="https://github.com/…">
        <div class="error"></div>
      </div>
      <div class="field third" data-field="eStart">
        <label for="f_eStart"><span>EEPROM start</span><span class="count"></span></label>
        <input type="text" id="f_eStart" maxlength="<?php echo $L['eStart']; ?>">
        <div class="hint">Blank, a number or <code>na</code></div>
        <div class="error"></div>
      </div>
      <div class="field third" data-field="eEnd">
        <label for="f_eEnd"><span>EEPROM end</span><span class="count"></span></label>
        <input type="text" id="f_eEnd" maxlength="<?php echo $L['eEnd']; ?>">
        <div class="hint">Blank, a number or <code>na</code></div>
        <div class="error"></div>
      </div>
      <div class="field third" data-field="eHash">
        <label for="f_eHash">EEPROM hash</label>
        <select id="f_eHash">
          <option value="">(blank)</option><option value="0">0</option><option value="1">1</option><option value="na">na</option>
        </select>
        <div class="error"></div>
      </div>
    </div>

    <div class="actions" style="margin-top:22px">
      <button class="btn" data-back>← Back</button>
      <button class="btn primary" data-next>Next: builds →</button>
    </div>
  </section>

  <!-- ============ Step 3: builds ============ -->
  <section class="card step" id="step-3" hidden>
    <h2>Builds</h2>
    <p class="lead">All files are stored in <code><?php echo GAME_DIRECTORY; ?>/</code>. Existing files are never overwritten.</p>
    <div id="buildErrors" class="notice err" hidden></div>

    <!-- package mode -->
    <div id="buildsPackage" hidden>
      <div class="notice info">The game runs from the package, so no separate .hex or .bin files are needed. Each build only needs a cart image.</div>
      <div class="builds" id="pkgBuilds"></div>
    </div>

    <!-- manual mode -->
    <div id="buildsManual" hidden>
      <div class="grid">
        <div class="field half" data-field="hex_main">
          <label>Program .hex<span class="req">*</span></label>
          <div class="file" data-input="hex_main" data-accept=".hex"></div>
          <div class="error"></div>
        </div>
        <div class="field half" data-field="png_main">
          <label>Cart image .png<span class="req">*</span></label>
          <div class="file" data-input="png_main" data-accept=".png"></div>
          <div class="hint">128 × 64 pixels.</div>
          <div class="error"></div>
        </div>
        <div class="field half" data-field="data_bin">
          <label>FX data .bin</label>
          <div class="file" data-input="data_bin" data-accept=".bin"></div>
          <div class="error"></div>
        </div>
        <div class="field half" data-field="save_bin">
          <label>FX save .bin</label>
          <div class="file" data-input="save_bin" data-accept=".bin"></div>
          <div class="error"></div>
        </div>
        <div class="field" data-field="primary_platform">
          <label>This .hex is for<span class="req">*</span></label>
          <div class="segmented" id="primaryPlatform">
            <label><input type="radio" name="primary" value="1">Arduboy FX</label>
            <label><input type="radio" name="primary" value="4">Arduboy Mini</label>
            <label><input type="radio" name="primary" value="both">FX and Mini (same .hex)</label>
          </div>
          <div class="hint" id="bothHint">If the game doesn't use the FX chip, the same .hex usually runs on both.</div>
          <div class="error"></div>
        </div>
      </div>

      <div id="altPanel" class="sub-panel" hidden>
        <label class="toggle"><input type="checkbox" id="altEnabled"> <span>Add a separate .hex for <span class="altName"></span></span></label>
        <div id="altFields" hidden style="margin-top:12px">
          <div class="grid">
            <div class="field half" data-field="hex_alt">
              <label><span><span class="altName"></span> .hex<span class="req">*</span></span></label>
              <div class="file" data-input="hex_alt" data-accept=".hex"></div>
              <div class="error"></div>
            </div>
            <div class="field half" data-field="png_alt">
              <label><span><span class="altName"></span> cart image</span></label>
              <div class="file" data-input="png_alt" data-accept=".png"></div>
              <div class="hint" id="pngAltHint">Optional - leave blank to use the same cart image for both builds.</div>
              <div class="error"></div>
            </div>
          </div>
          <div class="hint" id="altSharedHint" style="margin-top:8px"></div>
        </div>
      </div>
    </div>

    <div class="actions" style="margin-top:22px">
      <button class="btn" data-back>← Back</button>
      <button class="btn primary" data-next>Next: lists →</button>
    </div>
  </section>

  <!-- ============ Step 4: lists ============ -->
  <section class="card step" id="step-4" hidden>
    <h2>List entries</h2>
    <p class="lead">Tick each list the game should appear in, then pick its category and sequence.</p>
    <div id="listErrors" class="notice err" hidden></div>

    <div class="bulk">
      <strong>For ticked lists:</strong>
      category <select id="bulkCategory"></select>
      sequence <input type="text" id="bulkSeq" inputmode="numeric" value="<?php echo DEFAULT_SEQ; ?>">
      <button class="btn small" id="bulkApply">Apply</button>
      <span style="margin-left:auto">
        <button class="btn small" id="tickAll">Tick all</button>
        <button class="btn small" id="tickNone">Untick all</button>
      </span>
    </div>

    <table class="matrix">
      <thead><tr><th style="width:36px"></th><th>List</th><th>Category</th><th>Sequence</th></tr></thead>
      <tbody id="matrix"></tbody>
    </table>

    <div class="actions" style="margin-top:22px">
      <button class="btn" data-back>← Back</button>
      <button class="btn primary" data-next>Next: review →</button>
    </div>
  </section>

  <!-- ============ Step 5: review ============ -->
  <section class="card step" id="step-5" hidden>
    <h2>Review and save</h2>
    <p class="lead">Nothing has been saved yet. Everything below is written in one go.</p>
    <div id="saveErrors" class="notice err" hidden></div>
    <div id="review"></div>
    <div class="actions" style="margin-top:22px">
      <button class="btn" data-back>← Back</button>
      <button class="btn primary" id="saveBtn">Save game</button>
    </div>
  </section>

  <!-- ============ Done ============ -->
  <section class="card success" id="done" hidden></section>
</main>

<div class="overlay" id="overlay"><div class="box"><div class="spinner"></div><span>Saving…</span></div></div>

<script>
window.CREATE_GAME_DATA = <?php echo json_encode($pageData, JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>
<script>
(function () {
  'use strict';

  var D = window.CREATE_GAME_DATA;
  var FX = 1, MINI = 4;
  var DEVICE_PLATFORM = { arduboy: FX, arduboyfx: FX, arduboymini: MINI };
  var FIELDS = ['id', 'title', 'developer', 'version', 'description', 'website', 'source', 'eStart', 'eEnd', 'eHash'];

  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var encoder = new TextEncoder();
  function byteLength(s) { return encoder.encode(s).length; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }
  function platformName(p) { return D.platforms[p]; }
  function chip(p) { return '<span class="chip p' + p + '">' + esc(platformName(p)) + '</span>'; }
  function fmtBytes(n) { return n < 1024 ? n + ' B' : n < 1048576 ? (n / 1024).toFixed(1) + ' KB' : (n / 1048576).toFixed(1) + ' MB'; }
  function safeName(n) { return /^[A-Za-z0-9._() -]+$/.test(n); }
  function baseName(n) { return n.replace(/\.[^.]*$/, ''); }

  var state = {
    step: 1,
    maxStep: 1,
    mode: null,
    pkg: null,               // { file, info, builds: [{ platform, device, hex, data, save, image, imageKey, overridden }], skipped: [] }
    files: {},               // manual uploads by field name
    lists: {},               // listId -> { include, categoryId, seq }
    ackTitle: null           // title the duplicate warning was accepted for
  };

  // ------------------------------------------------------------------ steps
  function showStep(n) {
    state.step = n;
    state.maxStep = Math.max(state.maxStep, n);
    $$('.step').forEach(function (s) { s.hidden = s.id !== 'step-' + n; });
    $$('#stepper li').forEach(function (li) {
      var s = +li.dataset.step;
      li.className = s === n ? 'current' : (s < state.maxStep || s < n) ? 'done' : '';
    });
    if (n === 3) renderBuilds();
    if (n === 4) renderMatrix();
    if (n === 5) renderReview();
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  $$('#stepper li').forEach(function (li) {
    li.addEventListener('click', function () {
      var target = +li.dataset.step;
      if (li.classList.contains('done') && target < state.step) showStep(target);
      else if (li.classList.contains('done') && target > state.step) goForward(target);
    });
  });

  // Validates every step between here and the target before moving forward
  async function goForward(target) {
    for (var s = state.step; s < target; s++) {
      if (s !== state.step) showStep(s);
      if (!(await validateStep(s))) return;
    }
    showStep(target);
  }

  $$('[data-next]').forEach(function (b) {
    b.addEventListener('click', async function () {
      b.disabled = true;
      try { if (await validateStep(state.step)) showStep(state.step + 1); }
      finally { b.disabled = false; }
    });
  });
  $$('[data-back]').forEach(function (b) { b.addEventListener('click', function () { showStep(state.step - 1); }); });

  function validateStep(n) {
    if (n === 1) return validateSource();
    if (n === 2) return validateDetails();
    if (n === 3) return validateBuilds();
    if (n === 4) return validateLists();
    return Promise.resolve(true);
  }

  async function serverCheck(payload) {
    var fd = new FormData();
    fd.append('action', 'check');
    Object.keys(payload).forEach(function (k) {
      if (Array.isArray(payload[k])) payload[k].forEach(function (v) { fd.append(k + '[]', v); });
      else fd.append(k, payload[k]);
    });
    try {
      var res = await fetch(location.pathname, { method: 'POST', body: fd, cache: 'no-store' });
      var json = await res.json();
      if (res.status === 401) { alert(json.errors[0].message); return null; }
      return json;
    } catch (e) {
      console.warn('Check failed', e);
      return null;           // checks are advisory; the save validates everything again
    }
  }

  // ------------------------------------------------------------------ step 1: source
  function setMode(mode) {
    state.mode = mode;
    $$('.choice').forEach(function (c) { c.classList.toggle('selected', c.dataset.mode === mode); });
    $('#packagePanel').hidden = mode !== 'package';
  }
  $$('.choice').forEach(function (c) {
    c.addEventListener('click', function () { setMode(c.dataset.mode); });
    c.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setMode(c.dataset.mode); } });
  });

  var dz = $('#dropzone'), pkgInput = $('#pkgFile');
  dz.addEventListener('click', function () { pkgInput.click(); });
  dz.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pkgInput.click(); } });
  dz.addEventListener('dragover', function (e) { e.preventDefault(); dz.classList.add('over'); });
  dz.addEventListener('dragleave', function () { dz.classList.remove('over'); });
  dz.addEventListener('drop', function (e) {
    e.preventDefault(); dz.classList.remove('over');
    if (e.dataTransfer.files[0]) loadPackage(e.dataTransfer.files[0]);
  });
  pkgInput.addEventListener('change', function () { if (pkgInput.files[0]) loadPackage(pkgInput.files[0]); pkgInput.value = ''; });

  function findEntry(zip, name) {
    if (!name) return null;
    var exact = zip.file(name);
    if (exact) return exact;
    var base = name.split('/').pop().toLowerCase();
    return zip.filter(function (path) { return path.indexOf('__MACOSX') !== 0 && path.split('/').pop().toLowerCase() === base; })[0] || null;
  }

  async function loadPackage(file) {
    var err = $('#pkgError');
    err.hidden = true;
    $('#pkgSummary').innerHTML = '<p class="hint" style="margin-top:16px">Reading ' + esc(file.name) + '…</p>';
    try {
      if (!/\.arduboy$/i.test(file.name)) throw new Error('Choose a file ending in .arduboy.');
      if (!safeName(file.name)) throw new Error('"' + file.name + '": file names may only contain letters, numbers, spaces and . _ - ( ). Rename it and try again.');
      if ((D.directory + '/' + file.name).length > D.pathLimit) throw new Error('The file name is too long (the stored path must be at most ' + D.pathLimit + ' characters).');

      var zip = await JSZip.loadAsync(file);
      var infoEntry = findEntry(zip, 'info.json');
      if (!infoEntry) throw new Error('info.json not found in ' + file.name + '.');
      var info = JSON.parse((await infoEntry.async('string')).replace(/^\uFEFF/, ''));
      var binaries = Array.isArray(info.binaries) ? info.binaries : [];
      if (!binaries.length) throw new Error('info.json lists no binaries.');

      var firstImage = '';
      binaries.forEach(function (b) { if (!firstImage && b.cartimage) firstImage = b.cartimage; });
      if (!firstImage && info.screenshots && info.screenshots[0]) firstImage = info.screenshots[0].filename || '';
      var shared = { data: '', save: '' };
      binaries.forEach(function (b) { shared.data = shared.data || b.flashdata || ''; shared.save = shared.save || b.flashsave || ''; });

      var builds = [], skipped = [], seen = {};
      for (var i = 0; i < binaries.length; i++) {
        var b = binaries[i];
        var device = b.device || 'ArduboyFX';
        var platform = DEVICE_PLATFORM[String(device).toLowerCase()];
        if (!platform) { skipped.push(device + ' (not an FX or Mini device)'); continue; }
        if (seen[platform]) { skipped.push(device + ' (a ' + platformName(platform) + ' build is already in the package)'); continue; }
        seen[platform] = true;
        var imageName = b.cartimage || firstImage;
        var entry = findEntry(zip, imageName);
        var image = entry ? new File([await entry.async('blob')], imageName.split('/').pop(), { type: 'image/png' }) : null;
        builds.push({ platform: platform, device: device, hex: b.filename || '', data: b.flashdata || shared.data, save: b.flashsave || shared.save,
                      image: image, imageKey: entry ? entry.name : '', overridden: false });
      }
      builds.sort(function (a, b) { return a.platform - b.platform; });
      if (!builds.length) throw new Error('No Arduboy FX or Mini builds in the package. ' + skipped.join('; '));

      state.pkg = { file: file, info: info, builds: builds, skipped: skipped };
      fillFromInfo(info, binaries[0] || {});
      renderPackageSummary();
    } catch (e) {
      console.error(e);
      state.pkg = null;
      $('#pkgSummary').innerHTML = '';
      err.textContent = 'Could not read the package: ' + e.message;
      err.hidden = false;
    }
  }

  function fillFromInfo(info, bin) {
    function set(field, value) {
      if (value === undefined || value === null || value === '') return;
      $('#f_' + field).value = String(value);
    }
    set('title', info.title || bin.title);
    set('description', info.description);
    set('developer', info.author);
    set('version', info.version);
    set('website', info.url);
    set('source', info.sourceUrl);
    set('eStart', info.start);
    set('eEnd', info.end);
    if (info.hash !== undefined && info.hash !== null) set('eHash', (info.hash === true || info.hash == 1) ? '1' : '0');
    FIELDS.forEach(updateCount);
  }

  function renderPackageSummary() {
    var p = state.pkg, info = p.info;
    var first = p.builds.find(function (b) { return b.image; });
    var html = '<div class="pkg">' +
      (first ? '<img class="screen" id="pkgShot">' : '<div class="screen empty">No cart image</div>') +
      '<div class="meta"><div class="t">' + esc(info.title || p.file.name) + '</div>' +
      '<div class="a">' + [info.author, info.version && 'v' + info.version, p.file.name + ' (' + fmtBytes(p.file.size) + ')'].filter(Boolean).map(esc).join(' &nbsp;·&nbsp; ') + '</div>' +
      '<div>' + p.builds.map(function (b) { return chip(b.platform); }).join(' ') + '</div>' +
      '<p class="hint">' + p.builds.length + ' build' + (p.builds.length > 1 ? 's' : '') + ' will be created. The details have been copied into the next step for you to check.</p>' +
      (p.skipped.length ? '<div class="notice warn" style="margin:8px 0 0">Skipped: ' + esc(p.skipped.join('; ')) + '</div>' : '') +
      '</div></div>';
    $('#pkgSummary').innerHTML = html;
    if (first) $('#pkgShot').src = URL.createObjectURL(first.image);
  }

  async function validateSource() {
    var err = $('#pkgError');
    if (!state.mode) {
      err.textContent = 'Choose one of the two options.';
      err.hidden = false;
      $('#packagePanel').hidden = false;
      return false;
    }
    if (state.mode === 'package' && !state.pkg) {
      err.textContent = 'Choose an .arduboy file, or switch to entering the details manually.';
      err.hidden = false;
      return false;
    }
    if (state.mode === 'package') {
      if (state.pkg.file.size > D.uploadMax) {
        err.textContent = 'The package is ' + fmtBytes(state.pkg.file.size) + ' but the server accepts at most ' + fmtBytes(D.uploadMax) + ' per file.';
        err.hidden = false;
        return false;
      }
      var check = await serverCheck({ files: [state.pkg.file.name] });
      if (check && check.existing.length) {
        err.textContent = check.existing[0] + ' already exists on the server. Rename the file if it is a different game.';
        err.hidden = false;
        return false;
      }
    }
    err.hidden = true;
    return true;
  }

  // ------------------------------------------------------------------ step 2: details
  function fieldBox(name) { return $('[data-field="' + name + '"]'); }
  function setError(name, message) {
    var box = fieldBox(name);
    if (!box) return;
    box.classList.toggle('invalid', !!message);
    var e = $('.error', box);
    if (e) e.textContent = message || '';
  }
  function storedLength(name, value) {
    if (name !== 'description') return byteLength(value);
    // Stored with line breaks as <br/>
    return byteLength(value.trim().replace(/\r\n|\r|\n/g, '<br/>'));
  }
  function updateCount(name) {
    var limit = D.limits[name], box = fieldBox(name);
    if (!limit || !box) return;
    var count = $('.count', box);
    if (!count) return;
    var n = storedLength(name, $('#f_' + name).value);
    count.textContent = (n > limit * 0.8 || name === 'description') ? n + ' / ' + limit : '';
    count.classList.toggle('over', n > limit);
  }
  FIELDS.forEach(function (name) {
    var el = $('#f_' + name);
    el.addEventListener('input', function () { updateCount(name); setError(name, ''); });
  });

  function value(name) { return $('#f_' + name).value.trim(); }

  async function validateDetails() {
    var ok = true;
    function bad(name, msg) { setError(name, msg); if (ok) $('#f_' + name).focus(); ok = false; }
    FIELDS.forEach(function (n) { setError(n, ''); });

    if (!/^\d+$/.test(value('id')) || +value('id') <= 0) bad('id', 'Enter a whole number greater than 0.');
    ['title', 'developer', 'version'].forEach(function (n) { if (!value(n)) bad(n, D.labels[n] + ' is required.'); });
    Object.keys(D.limits).forEach(function (n) {
      var len = storedLength(n, $('#f_' + n).value.trim());
      if (len > D.limits[n]) bad(n, 'Too long: ' + len + ' characters, the maximum is ' + D.limits[n] + '.' + (len !== $('#f_' + n).value.trim().length ? ' (Accented and non-Latin characters count as more than one.)' : ''));
    });
    ['website', 'source'].forEach(function (n) {
      var v = value(n);
      if (v && !/^(https?|ftp):\/\/[^\s"<>]+$/i.test(v)) bad(n, 'Enter a full URL starting with https://');
    });
    ['eStart', 'eEnd'].forEach(function (n) {
      var v = value(n);
      if (v && v.toLowerCase() !== 'na' && !/^\d+$/.test(v)) bad(n, 'Blank, a number or na.');
    });
    if (!ok) return false;

    var warn = $('#titleWarning');
    var check = await serverCheck({ id: value('id'), title: value('title') });
    if (!check) return true;
    if (check.idTaken !== false) { bad('id', 'ID ' + value('id') + ' is already used by "' + check.idTaken + '".'); return false; }
    if (check.titleMatches.length && state.ackTitle !== value('title').toLowerCase()) {
      warn.innerHTML = '<strong>A game with this title already exists:</strong> ' +
        check.titleMatches.map(function (m) { return esc(m.title) + ' (ID ' + esc(m.id) + ')'; }).join(', ') +
        '. Click <em>Next</em> again to add it anyway.';
      warn.hidden = false;
      state.ackTitle = value('title').toLowerCase();
      return false;
    }
    warn.hidden = true;
    return true;
  }

  // ------------------------------------------------------------------ step 3: builds
  // File pickers: <div class="file" data-input="name" data-accept=".ext">
  $$('.file[data-input]').forEach(function (box) {
    var name = box.dataset.input;
    box.innerHTML = '<span class="name">No file chosen</span><button type="button" class="clear" title="Remove">×</button>' +
                    '<button type="button" class="btn small">Choose…</button><input type="file" accept="' + box.dataset.accept + '">';
    var input = $('input', box);
    $('.btn', box).addEventListener('click', function () { input.click(); });
    $('.clear', box).addEventListener('click', function () { setFile(name, null); });
    input.addEventListener('change', function () { setFile(name, input.files[0] || null); input.value = ''; });
  });

  function setFile(name, file) {
    var box = $('.file[data-input="' + name + '"]');
    if (file) state.files[name] = file; else delete state.files[name];
    $('.name', box).textContent = file ? file.name + ' (' + fmtBytes(file.size) + ')' : 'No file chosen';
    $('.name', box).classList.toggle('set', !!file);
    box.classList.toggle('has', !!file);
    setError(name, '');
    $('#buildErrors').hidden = true;
    if (name === 'data_bin' || name === 'save_bin') updatePlatformOptions();
    if (name === 'png_main' || name === 'png_alt') checkSharedImage();
  }

  // Choosing the same cart image for the second build is fine: it is stored once
  async function checkSharedImage() {
    var a = state.files.png_main, b = state.files.png_alt;
    state.altImageShared = !!(a && b && a.name === b.name && await sameBytes(a, new Uint8Array(await b.arrayBuffer())));
    updatePlatformOptions();
  }

  function primaryValue() { var r = $('input[name=primary]:checked'); return r ? r.value : ''; }

  function updatePlatformOptions() {
    var hasBins = !!(state.files.data_bin || state.files.save_bin);
    var both = $('input[name=primary][value=both]');
    both.disabled = hasBins;
    if (hasBins && both.checked) both.checked = false;
    $('#bothHint').textContent = hasBins
      ? 'With FX data or save files the .hex is device specific: choose its platform. You can add a second .hex for the other platform below.'
      : 'If the game doesn\'t use the FX chip, the same .hex usually runs on both.';
    var p = primaryValue();
    var alt = p === '1' ? MINI : p === '4' ? FX : 0;
    $('#altPanel').hidden = !alt;
    $$('.altName').forEach(function (s) { s.textContent = alt ? platformName(alt) : ''; });
    $('#altFields').hidden = !alt || !$('#altEnabled').checked;
    var shared = [];
    if (!state.files.png_alt || state.altImageShared) shared.push('cart image');
    if (hasBins) shared.push('FX data and save files');
    $('#altSharedHint').textContent = shared.length ? 'The ' + shared.join(', ') + ' above ' + (hasBins ? 'are' : 'is') + ' shared by both builds.' : '';
    $('#pngAltHint').textContent = state.altImageShared
      ? 'Same image as above - it is stored once and used by both builds.'
      : 'Optional - leave blank to use the same cart image for both builds.';
    setError('primary_platform', '');
  }
  $$('input[name=primary]').forEach(function (r) { r.addEventListener('change', updatePlatformOptions); });
  $('#altEnabled').addEventListener('change', updatePlatformOptions);

  function renderBuilds() {
    $('#buildsPackage').hidden = state.mode !== 'package';
    $('#buildsManual').hidden = state.mode !== 'manual';
    if (state.mode === 'manual') { updatePlatformOptions(); return; }

    var box = $('#pkgBuilds');
    box.innerHTML = '';
    state.pkg.builds.forEach(function (b, i) {
      var card = document.createElement('div');
      card.className = 'build';
      card.innerHTML = '<h3>' + chip(b.platform) + ' <span class="hint" style="font-weight:400">device ' + esc(b.device) + '</span></h3>' +
        (b.image ? '<img class="screen">' : '<div class="screen empty">No image in the package</div>') +
        '<div class="files">Program <code>' + esc(b.hex || '-') + '</code>' +
        (b.data ? '<br>Data <code>' + esc(b.data) + '</code>' : '') + (b.save ? '<br>Save <code>' + esc(b.save) + '</code>' : '') + '</div>' +
        '<div class="field" data-field="image_' + b.platform + '" style="margin:0"><button type="button" class="btn small">' + (b.image ? 'Replace image…' : 'Choose image…') + '</button>' +
        ' <span class="hint">' + (b.overridden ? esc(b.image.name) : '') + '</span>' +
        '<input type="file" accept=".png" hidden><div class="error"></div></div>';
      box.appendChild(card);
      if (b.image) {
        var img = $('img', card);
        img.src = URL.createObjectURL(b.image);
        img.onload = function () {
          if (img.naturalWidth !== 128 || img.naturalHeight !== 64) $('.hint', $('.field', card)).textContent = 'Image is ' + img.naturalWidth + ' × ' + img.naturalHeight + ' (128 × 64 expected).';
        };
      }
      var input = $('input[type=file]', card);
      $('.btn', card).addEventListener('click', function () { input.click(); });
      input.addEventListener('change', async function () {
        var f = input.files[0];
        if (!f) return;
        b.image = f; b.overridden = true; b.imageKey = 'upload:' + i;
        // The server stores identical images once; mirror that so the review shows the right files
        var bytes = new Uint8Array(await f.arrayBuffer());
        for (var k = 0; k < state.pkg.builds.length; k++) {
          var other = state.pkg.builds[k];
          if (other !== b && other.image && await sameBytes(other.image, bytes)) { b.imageKey = other.imageKey; break; }
        }
        renderBuilds();
      });
    });
  }

  async function sameBytes(file, bytes) {
    if (file.size !== bytes.length) return false;
    var other = new Uint8Array(await file.arrayBuffer());
    for (var i = 0; i < bytes.length; i++) if (other[i] !== bytes[i]) return false;
    return true;
  }

  // Paths the server will create, used for the existence check and the review
  function plannedFiles() {
    var dir = D.directory + '/', out = [];
    if (state.mode === 'package') {
      out.push({ label: 'Package', path: dir + state.pkg.file.name, size: state.pkg.file.size });
      var base = baseName(state.pkg.file.name), first = null;
      state.pkg.builds.forEach(function (b) {
        if (!b.image) return;
        if (first && first.imageKey === b.imageKey) return;
        var suffix = first ? (b.platform === MINI ? '_Mini' : '_FX') : '';
        out.push({ label: platformName(b.platform) + ' image', path: dir + base + suffix + '.png', size: b.image.size });
        if (!first) first = b;
      });
    } else {
      var labels = { hex_main: 'Program', png_main: 'Cart image', data_bin: 'FX data', save_bin: 'FX save', hex_alt: 'Second program', png_alt: 'Second cart image' };
      Object.keys(labels).forEach(function (k) {
        if ((k === 'hex_alt' || k === 'png_alt') && !altActive()) return;
        if (k === 'png_alt' && state.altImageShared) return;
        if (state.files[k]) out.push({ label: labels[k], path: dir + state.files[k].name, size: state.files[k].size, field: k });
      });
    }
    return out;
  }

  function altActive() { var p = primaryValue(); return (p === '1' || p === '4') && $('#altEnabled').checked; }

  function platformsChosen() {
    if (state.mode === 'package') return state.pkg ? state.pkg.builds.map(function (b) { return b.platform; }) : [];
    var p = primaryValue();
    if (p === 'both') return [FX, MINI];
    if (!p) return [];
    var list = [+p];
    if (altActive() && state.files.hex_alt) list.push(+p === FX ? MINI : FX);
    return list.sort();
  }

  async function looksLikeHex(file) {
    var head = (await file.slice(0, 64).text()).trim();
    return head.charAt(0) === ':';
  }

  async function validateBuilds() {
    var ok = true, errBox = $('#buildErrors'), messages = [];
    function bad(field, msg) { setError(field, msg); messages.push(msg); ok = false; }

    if (state.mode === 'package') {
      state.pkg.builds.forEach(function (b) { if (!b.image) bad('image_' + b.platform, 'Choose a cart image for ' + platformName(b.platform) + '.'); });
      state.pkg.builds.forEach(function (b) { if (b.image && !/\.png$/i.test(b.image.name)) bad('image_' + b.platform, 'The ' + platformName(b.platform) + ' image must be a .png file.'); });
    } else {
      var p = primaryValue();
      ['hex_main', 'png_main', 'data_bin', 'save_bin', 'hex_alt', 'png_alt', 'primary_platform'].forEach(function (f) { setError(f, ''); });
      if (!state.files.hex_main) bad('hex_main', 'Choose the .hex file.');
      if (!state.files.png_main) bad('png_main', 'Choose the cart image.');
      if (!p) bad('primary_platform', 'Choose the platform this .hex is for.');
      if (altActive() && !state.files.hex_alt) bad('hex_alt', 'Choose the ' + platformName(+p === FX ? MINI : FX) + ' .hex, or untick "Add a separate .hex".');

      var exts = { hex_main: 'hex', png_main: 'png', data_bin: 'bin', save_bin: 'bin', hex_alt: 'hex', png_alt: 'png' };
      for (var k in exts) {
        var f = state.files[k];
        if (!f || ((k === 'hex_alt' || k === 'png_alt') && !altActive())) continue;
        if (f.name.split('.').pop().toLowerCase() !== exts[k]) { bad(k, f.name + ' is not a .' + exts[k] + ' file.'); continue; }
        if (!safeName(f.name)) { bad(k, '"' + f.name + '": file names may only contain letters, numbers, spaces and . _ - ( )'); continue; }
        if ((D.directory + '/' + f.name).length > D.pathLimit) { bad(k, 'The file name is too long.'); continue; }
        if (f.size > D.uploadMax) { bad(k, f.name + ' is larger than the server allows (' + fmtBytes(D.uploadMax) + ').'); continue; }
        if (exts[k] === 'hex' && !(await looksLikeHex(f))) bad(k, f.name + ' does not look like an Intel .hex file.');
      }
    }
    if (ok) {
      var planned = plannedFiles(), seen = {};
      planned.forEach(function (pf) {
        if (seen[pf.path]) bad(pf.field || '', pf.label + ' and ' + seen[pf.path] + ' have the same file name (' + pf.path + '). Rename one of them.');
        seen[pf.path] = pf.label;
      });
      if (ok) {
        var check = await serverCheck({ files: planned.map(function (pf) { return pf.path.split('/').pop(); }) });
        if (check && check.existing.length) {
          check.existing.forEach(function (path) {
            var pf = planned.find(function (x) { return x.path === path; });
            bad(pf && pf.field || '', path + ' already exists on the server. Rename your file' + (state.mode === 'package' ? ' (.arduboy - images are named after it)' : '') + '.');
          });
        }
      }
    }
    if (!ok) {
      errBox.innerHTML = '<strong>Please fix the following:</strong><ul>' + messages.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
      errBox.hidden = false;
    } else errBox.hidden = true;
    return ok;
  }

  // ------------------------------------------------------------------ step 4: list matrix
  D.lists.forEach(function (l) {
    var defaultCategory = l.fixedCategory != null ? l.fixedCategory : l.categories[0] ? l.categories[0].id : '';
    state.lists[l.id] = { include: D.defaultLists.indexOf(l.id) >= 0, categoryId: defaultCategory, seq: String(D.defaultSeq), touched: false };
  });

  function categoryName(list, id) {
    var cat = list.categories.find(function (c) { return c.id === +id; });
    return cat ? cat.name : 'Category ' + id;
  }

  function visibleLists() {
    var platforms = platformsChosen();
    return D.lists.filter(function (l) { return platforms.indexOf(l.platform) >= 0; });
  }

  function renderMatrix() {
    var rows = visibleLists(), tbody = $('#matrix'), html = '', lastPlatform = null;
    rows.forEach(function (l) {
      if (l.platform !== lastPlatform) {
        html += '<tr class="group"><td colspan="4">' + chip(l.platform) + '</td></tr>';
        lastPlatform = l.platform;
      }
      var c = state.lists[l.id];
      html += '<tr data-list="' + l.id + '" class="' + (c.include ? '' : 'off') + '">' +
        '<td><input type="checkbox" ' + (c.include ? 'checked' : '') + ' aria-label="Include ' + esc(l.name) + '"></td>' +
        '<td><div>' + esc(l.name) + '</div><div class="file-name">' + esc(l.file) + '</div></td>' +
        (l.fixedCategory != null
          ? '<td><span class="chip grey">Default</span></td>'
          : '<td><select>' + (l.categories.length ? '' : '<option value="">(no categories)</option>') +
            l.categories.map(function (cat) { return '<option value="' + cat.id + '"' + (String(cat.id) === String(c.categoryId) ? ' selected' : '') + '>' + esc(cat.name) + '</option>'; }).join('') +
            '</select></td>') +
        '<td><input type="text" class="seq" inputmode="numeric" value="' + esc(c.seq) + '"></td></tr>';
    });
    tbody.innerHTML = html || '<tr><td colspan="4" class="hint">No lists for the chosen platforms.</td></tr>';

    $$('tr[data-list]', tbody).forEach(function (tr) {
      var c = state.lists[tr.dataset.list];
      $('input[type=checkbox]', tr).addEventListener('change', function (e) { c.include = e.target.checked; tr.classList.toggle('off', !c.include); tr.classList.remove('bad'); });
      if ($('select', tr)) $('select', tr).addEventListener('change', function (e) { c.categoryId = e.target.value; tr.classList.remove('bad'); });
      $('input.seq', tr).addEventListener('input', function (e) { c.seq = e.target.value.trim(); tr.classList.remove('bad'); });
    });

    // Bulk category: every category name used by the visible lists
    var names = [];
    rows.forEach(function (l) { if (l.fixedCategory == null) l.categories.forEach(function (cat) { if (names.indexOf(cat.name) < 0) names.push(cat.name); }); });
    names.sort(function (a, b) { return a.localeCompare(b); });
    var bulk = $('#bulkCategory'), previous = bulk.value;
    bulk.innerHTML = '<option value="">(leave as is)</option>' + names.map(function (n) { return '<option' + (n === previous ? ' selected' : '') + '>' + esc(n) + '</option>'; }).join('');
    $('#listErrors').hidden = true;
  }

  $('#bulkApply').addEventListener('click', function () {
    var name = $('#bulkCategory').value, seq = $('#bulkSeq').value.trim(), missing = [];
    visibleLists().forEach(function (l) {
      var c = state.lists[l.id];
      if (!c.include) return;
      if (name && l.fixedCategory == null) {
        var cat = l.categories.find(function (x) { return x.name.toLowerCase() === name.toLowerCase(); });
        if (cat) c.categoryId = cat.id; else missing.push(l.name);
      }
      if (seq !== '') c.seq = seq;
    });
    renderMatrix();
    if (missing.length) {
      $('#listErrors').className = 'notice warn';
      $('#listErrors').textContent = 'No "' + name + '" category in: ' + missing.join(', ') + ' - choose one for these by hand.';
      $('#listErrors').hidden = false;
    }
  });
  $('#tickAll').addEventListener('click', function () { visibleLists().forEach(function (l) { state.lists[l.id].include = true; }); renderMatrix(); });
  $('#tickNone').addEventListener('click', function () { visibleLists().forEach(function (l) { state.lists[l.id].include = false; }); renderMatrix(); });

  function chosenEntries() {
    return visibleLists().filter(function (l) { return state.lists[l.id].include; }).map(function (l) {
      var c = state.lists[l.id];
      return { listId: l.id, categoryId: +c.categoryId, seq: c.seq, list: l };
    });
  }

  function validateLists() {
    var box = $('#listErrors'), messages = [];
    $$('#matrix tr.bad').forEach(function (tr) { tr.classList.remove('bad'); });
    chosenEntries().forEach(function (e) {
      var tr = $('#matrix tr[data-list="' + e.listId + '"]'), rowOk = true;
      if (!e.categoryId) { messages.push('Choose a category for ' + e.list.name + '.'); rowOk = false; }
      if (!/^\d+$/.test(e.seq) || +e.seq > D.maxSeq) { messages.push('Sequence for ' + e.list.name + ' must be a whole number from 0 to ' + D.maxSeq + '.'); rowOk = false; }
      if (!rowOk && tr) tr.classList.add('bad');
    });
    if (messages.length) {
      box.className = 'notice err';
      box.innerHTML = '<ul>' + messages.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
      box.hidden = false;
      return Promise.resolve(false);
    }
    if (!chosenEntries().length && !confirm('No lists are ticked, so the game will not appear in any cart. Continue anyway?')) return Promise.resolve(false);
    box.hidden = true;
    return Promise.resolve(true);
  }

  // ------------------------------------------------------------------ step 5: review & save
  function storedDescription() {
    return $('#f_description').value.trim().replace(/\r\n|\r|\n/g, '<br/>').replace(/;/g, ',').replace(/"/g, "'");
  }

  function renderReview() {
    var row = function (k, v) { return '<dt>' + esc(k) + '</dt><dd>' + (v === '' || v == null ? '<span class="hint">-</span>' : v) + '</dd>'; };
    var edit = function (step) { return '<a data-goto="' + step + '">Edit</a>'; };
    var html = '<div class="review-section"><h3>Game ' + edit(2) + '</h3><dl class="review">' +
      row('ID', esc(value('id'))) + row('Title', esc(value('title'))) + row('Developer', esc(value('developer'))) +
      row('Version', esc(value('version'))) + row('Website', esc(value('website'))) + row('Source', esc(value('source'))) +
      row('EEPROM', esc([value('eStart') || '-', value('eEnd') || '-', $('#f_eHash').value || '-'].join(' / ')) + ' <span class="hint">(start / end / hash)</span>') +
      row('Description', esc(storedDescription())) + '</dl></div>';

    var builds = platformsChosen();
    html += '<div class="review-section"><h3>Builds ' + edit(3) + '</h3><dl class="review">' +
      row('Platforms', builds.map(chip).join(' ')) +
      row('Source', state.mode === 'package' ? 'Package ' + esc(state.pkg.file.name) : 'Manual upload' +
          (primaryValue() === 'both' ? ' - one .hex for FX and Mini' : '')) + '</dl>';
    var planned = plannedFiles(), total = 0;
    html += '<table class="matrix" style="margin-top:10px"><thead><tr><th>File</th><th>Saved as</th><th style="text-align:right">Size</th></tr></thead><tbody>' +
      planned.map(function (pf) { total += pf.size; return '<tr><td>' + esc(pf.label) + '</td><td><code>' + esc(pf.path) + '</code></td><td style="text-align:right">' + fmtBytes(pf.size) + '</td></tr>'; }).join('') +
      '</tbody></table></div>';

    var entries = chosenEntries();
    html += '<div class="review-section"><h3>List entries ' + edit(4) + '</h3>' + (entries.length
      ? '<table class="matrix"><thead><tr><th>List</th><th>Platform</th><th>Category</th><th>Sequence</th></tr></thead><tbody>' +
        entries.map(function (e) {
          return '<tr><td>' + esc(e.list.name) + '</td><td>' + chip(e.list.platform) + '</td><td>' + esc(e.list.fixedCategory != null ? 'Default' : categoryName(e.list, e.categoryId)) + '</td><td>' + esc(e.seq) + '</td></tr>';
        }).join('') + '</tbody></table>'
      : '<div class="notice warn">No lists ticked - the game will not appear in any cart.</div>') + '</div>';

    if (total > D.postMax * 0.95) html = '<div class="notice warn">The files total ' + fmtBytes(total) + '; the server accepts about ' + fmtBytes(D.postMax) + ' per save.</div>' + html;

    $('#review').innerHTML = html;
    $$('#review [data-goto]').forEach(function (a) { a.addEventListener('click', function () { showStep(+a.dataset.goto); }); });
    $('#saveErrors').hidden = true;
  }

  $('#saveBtn').addEventListener('click', async function () {
    var btn = this, fd = new FormData();
    fd.append('action', 'save');
    FIELDS.forEach(function (n) { fd.append(n, $('#f_' + n).value.trim()); });
    fd.append('mode', state.mode);
    if (state.mode === 'package') {
      fd.append('arduboy_file', state.pkg.file, state.pkg.file.name);
      state.pkg.builds.forEach(function (b) { if (b.image) fd.append('image_' + b.platform, b.image, b.image.name); });
    } else {
      fd.append('primary_platform', primaryValue());
      ['hex_main', 'png_main', 'data_bin', 'save_bin'].forEach(function (k) { if (state.files[k]) fd.append(k, state.files[k], state.files[k].name); });
      if (altActive()) {
        fd.append('alt_enabled', '1');
        ['hex_alt', 'png_alt'].forEach(function (k) { if (state.files[k]) fd.append(k, state.files[k], state.files[k].name); });
      }
    }
    fd.append('lists', JSON.stringify(chosenEntries().map(function (e) { return { listId: e.listId, categoryId: e.categoryId, seq: e.seq }; })));

    btn.disabled = true;
    $('#overlay').classList.add('show');
    var result;
    try {
      var res = await fetch(location.pathname, { method: 'POST', body: fd });
      var text = await res.text();
      try { result = JSON.parse(text); }
      catch (e) { result = { ok: false, errors: [{ step: 5, message: 'Unexpected response from the server (HTTP ' + res.status + '): ' + text.slice(0, 300) }] }; }
    } catch (e) {
      result = { ok: false, errors: [{ step: 5, message: 'Could not reach the server: ' + e.message }] };
    }
    $('#overlay').classList.remove('show');
    btn.disabled = false;

    if (!result.ok) {
      var box = $('#saveErrors');
      box.innerHTML = '<strong>Nothing was saved.</strong><ul>' + result.errors.map(function (e) {
        if (e.field) setError(e.field, e.message);
        return '<li>' + esc(e.message) + (e.step && e.step < 5 ? ' <a data-goto="' + e.step + '">Go to step ' + e.step + '</a>' : '') + '</li>';
      }).join('') + '</ul>';
      box.hidden = false;
      $$('#saveErrors [data-goto]').forEach(function (a) { a.addEventListener('click', function () { showStep(+a.dataset.goto); }); });
      return;
    }
    showDone(result);
  });

  function showDone(r) {
    $$('.step').forEach(function (s) { s.hidden = true; });
    $$('#stepper li').forEach(function (li) { li.className = 'done'; li.style.pointerEvents = 'none'; });
    var done = $('#done');
    done.innerHTML = '<div class="tick">✓</div><h2>' + esc(r.title) + ' has been added</h2>' +
      '<p class="lead" style="margin-bottom:12px">Title ID ' + esc(r.titleId) + ' · cart size ' + fmtBytes(r.size) + '</p>' +
      '<div>' + r.builds.map(function (b) { return '<span class="chip ' + (b.platform === platformName(FX) ? 'p1' : 'p4') + '">' + esc(b.platform) + '</span>'; }).join(' ') + '</div>' +
      (r.warnings && r.warnings.length ? '<div class="notice warn" style="max-width:560px;margin:12px auto">' + r.warnings.map(esc).join('<br>') + '</div>' : '') +
      '<p class="hint">' + (r.lists.length ? 'Added to ' + r.lists.map(esc).join(', ') + '.' : 'Not added to any list.') + '</p>' +
      '<div class="links"><a class="btn primary" href="' + esc(location.pathname) + '">Add another game</a>' +
      '<a class="btn" href="CreateListDetail.php?titleId=' + encodeURIComponent(r.titleId) + '">Add to another list</a></div>';
    done.hidden = false;
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  // ------------------------------------------------------------------ start
  FIELDS.forEach(updateCount);
  updatePlatformOptions();
  showStep(1);
  window.addEventListener('beforeunload', function (e) {
    if (!$('#done').hidden || (!state.pkg && !value('title'))) return;
    e.preventDefault(); e.returnValue = '';
  });
})();
</script>
</body>
</html>
