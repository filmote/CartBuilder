<?php
// Cart size calculation, shared by Cart_UpdateSizes.php and CreateGame.php.
// Titles.Size is the flash space a game takes on a cart: header + program + FX data + FX save.

require_once 'ArduboyPackage.php';

function size_align($size, $al) {
    return ceil($size / $al) * $al;
}

// Program bytes from Intel hex text, trimmed to the last used 256-byte page. false if invalid.
function size_parse_hex($text) {
    $bytes = str_repeat(chr(0xFF), 29 * 1024);
    $flash_end = 0;
    foreach (preg_split('/\r\n|\r|\n/', $text) as $rcd) {
        if ($rcd === '' || $rcd[0] != ':') continue;
        $rcd = @pack("H*", substr(trim($rcd), 1));
        if (strlen($rcd) < 5) return false;
        $rcd_len  = ord($rcd[0]);
        $rcd_typ  = ord($rcd[3]);
        $rcd_addr = ord($rcd[1]) * 256 + ord($rcd[2]);
        if (strlen($rcd) < 5 + $rcd_len) return false;
        $checksum = ord($rcd[4 + $rcd_len]);
        if (($rcd_typ == 0) && ($rcd_len > 0)) {
            $flash_addr = $rcd_addr;
            for ($i = 0; $i < 4 + $rcd_len; $i++) {
                $checksum += ord($rcd[$i]);
                if ($i >= 4) {
                    $bytes[$flash_addr] = $rcd[$i];
                    $flash_addr++;
                }
            }
            if ($flash_addr > $flash_end) $flash_end = $flash_addr;
            if ($checksum & 0xFF != 0) return false;
        }
    }
    $flash_end = ($flash_end + 255) & 0xFF00;
    return substr($bytes, 0, $flash_end);
}

function size_load_hex_file($filename) {
    if (!is_file($filename)) return false;
    return size_parse_hex(file_get_contents($filename));
}

function size_padded_length($bytes, $page) {
    if (!is_string($bytes) || $bytes === '') return 0;
    return strlen($bytes) + ($page - strlen($bytes) % $page) % $page;
}

function size_total($programsize, $datasize, $savesize) {
    $size = 256 + 1024;
    $size = size_align($size, 256) + $programsize;
    $size = size_align($size, 256) + $datasize;
    $size = size_align($size, 4096) + $savesize;
    $size = size_align($size, 256) + 256;
    return (int)$size;
}

// Recalculates Titles.Size for one title ID, or every title when $id is null.
// Returns a list of array('id', 'title', 'size') or array('id', 'title', 'error').
function cart_recalculate_sizes($conn, $id = null) {
    $query = "SELECT distinct ti.ID, ti.Title, case when coalesce(ti.ArduboyFile, '') <> '' then '' else bu.Hex end, case when coalesce(ti.ArduboyFile, '') <> '' then '' else bu.Data end, case when coalesce(ti.ArduboyFile, '') <> '' then '' else bu.Save end, ti.size, coalesce(ti.ArduboyFile, '') FROM Titles ti inner join Builds bu on ti.ID = bu.ID where bu.PlatformID in (1,4)";
    if ($id !== null) $query .= " and ti.ID = " . (int)$id;

    $results = array();
    $export = $conn->query($query);
    if ($export === false) return array(array('id' => $id, 'title' => '', 'error' => $conn->error));

    while ($row = $export->fetch_row()) {
        list($titleId, $title, $binPath, $dataPath, $savePath, , $arduboyPath) = $row;

        if ($arduboyPath != "") {
            // Complete .arduboy upload: size the FX binary inside it
            $package = arduboy_load($arduboyPath, 'ArduboyFX');
            if (!is_array($package)) {
                $results[] = array('id' => $titleId, 'title' => $title, 'error' => $package);
                continue;
            }
            $program = size_parse_hex($package['hex']);
            $datasize = size_padded_length($package['data'], 256);
            $savesize = size_padded_length($package['save'], 4096);
        } else {
            $program = size_load_hex_file($binPath);
            $datasize = is_file($dataPath) ? size_padded_length(file_get_contents($dataPath), 256) : 0;
            $savesize = is_file($savePath) ? size_padded_length(file_get_contents($savePath), 4096) : 0;
        }
        if ($program === false) {
            $results[] = array('id' => $titleId, 'title' => $title, 'error' => 'could not read ' . ($arduboyPath != '' ? $arduboyPath : $binPath));
            continue;
        }

        $size = size_total(strlen($program), $datasize, $savesize);
        $conn->query("update Titles set size = " . (int)$size . " where id = " . (int)$titleId);
        $results[] = array('id' => $titleId, 'title' => $title, 'size' => $size);
    }
    return $results;
}
?>
