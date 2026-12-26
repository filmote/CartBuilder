<?php
// Helpers for reading a .arduboy package (a zip with info.json, hex, data / save bins and images)
// without extracting it to disk. Uses its own small zip reader, so PHP's zip extension (ZipArchive)
// is not needed - only zlib's gzinflate(), which is part of almost every PHP install.

function arduboy_is_package($path) {
    return is_string($path) && preg_match('/\.arduboy$/i', $path);
}

// Minimal read-only zip reader: stored and deflated entries, no encryption, no zip64.
// (.arduboy files are a few MB at most, so the whole file is read into memory.)
class ArduboyZip {
    private $bytes;
    private $entries = array();   // name => array(method, flags, compressedSize, size, localOffset)
    public  $error = '';

    function __construct($path) {
        $this->bytes = @file_get_contents($path);
        if ($this->bytes === false) { $this->error = 'Unable to read "' . $path . '".'; return; }

        // End of central directory record: within the last 64K + 22 bytes
        $tail = substr($this->bytes, -65557);
        $pos = strrpos($tail, "PK\x05\x06");
        if ($pos === false) { $this->error = '"' . $path . '" is not a zip file.'; return; }
        $eocd = unpack('vdisk/vcdDisk/vdiskEntries/ventries/VcdSize/VcdOffset', substr($tail, $pos + 4, 16));
        if ($eocd['cdOffset'] == 0xFFFFFFFF || $eocd['entries'] == 0xFFFF) { $this->error = '"' . $path . '" is a zip64 file, which is not supported.'; return; }

        $p = $eocd['cdOffset'];
        for ($i = 0; $i < $eocd['entries']; $i++) {
            if (substr($this->bytes, $p, 4) !== "PK\x01\x02") { $this->error = '"' . $path . '" has a damaged zip directory.'; return; }
            $h = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnameLen/vextraLen/vcommentLen/vdisk/vintAttr/VextAttr/Voffset', substr($this->bytes, $p + 4, 42));
            $name = substr($this->bytes, $p + 46, $h['nameLen']);
            $this->entries[$name] = array($h['method'], $h['flags'], $h['csize'], $h['size'], $h['offset']);
            $p += 46 + $h['nameLen'] + $h['extraLen'] + $h['commentLen'];
        }
    }

    function names() { return array_keys($this->entries); }

    // Returns the entry's contents, or false if it is missing or cannot be decoded.
    function get($name) {
        if (!isset($this->entries[$name])) return false;
        list($method, $flags, $csize, $size, $offset) = $this->entries[$name];
        if ($flags & 1) return false;                                   // encrypted
        if (substr($this->bytes, $offset, 4) !== "PK\x03\x04") return false;
        $l = unpack('vnameLen/vextraLen', substr($this->bytes, $offset + 26, 4));
        $raw = substr($this->bytes, $offset + 30 + $l['nameLen'] + $l['extraLen'], $csize);
        if ($method == 0) return $raw;                                  // stored
        if ($method == 8 && function_exists('gzinflate')) return @gzinflate($raw);   // deflated
        return false;
    }
}

// Opens a package. Returns an ArduboyZip, or a string describing what went wrong.
function arduboy_open($path) {
    if (!is_file($path)) return 'Unable to find "' . $path . '".';
    $zip = new ArduboyZip($path);
    return $zip->error === '' ? $zip : $zip->error;
}

// Finds a file inside the zip by its exact name, or by its base name (ignoring __MACOSX junk).
function arduboy_find_entry($zip, $name) {
    if ($name === null || $name === '') return false;
    $bytes = $zip->get($name);
    if ($bytes !== false) return $bytes;
    $base = strtolower(basename($name));
    foreach ($zip->names() as $entry) {
        if (strpos($entry, '__MACOSX') === 0) continue;
        if (strtolower(basename($entry)) === $base) return $zip->get($entry);
    }
    return false;
}

// Decodes info.json, ignoring a UTF-8 byte-order mark some tools write at the start.
function arduboy_decode_info($json) {
    if ($json === false) return null;
    if (substr($json, 0, 3) === "\xEF\xBB\xBF") $json = substr($json, 3);
    $info = json_decode($json, true);
    return is_array($info) ? $info : null;
}

// Picks the binary to use for a device, falling back to the closest match, then the first one.
function arduboy_pick_binary($binaries, $device) {
    $prefer = (strcasecmp($device, 'ArduboyMini') == 0)
        ? array('ArduboyMini', 'ArduboyFX', 'Arduboy')
        : array('ArduboyFX', 'Arduboy', 'ArduboyMini');
    if (strcasecmp($device, 'Arduboy') == 0) $prefer = array('Arduboy', 'ArduboyFX', 'ArduboyMini');
    foreach ($prefer as $want) {
        foreach ($binaries as $b) {
            $d = isset($b['device']) ? $b['device'] : 'ArduboyFX';
            if (strcasecmp($d, $want) == 0) return $b;
        }
    }
    return count($binaries) ? $binaries[0] : null;
}

// Returns array('info' => ..., 'binary' => ..., 'hex' => text, 'data' => bytes, 'save' => bytes)
// or a string describing what went wrong. Data / save are '' when the binary has none.
function arduboy_load($path, $device) {
    $zip = arduboy_open($path);
    if (is_string($zip)) return $zip;

    $json = arduboy_find_entry($zip, 'info.json');
    $info = arduboy_decode_info($json);
    if (!is_array($info)) return '"' . $path . '" has no readable info.json.';
    $binaries = isset($info['binaries']) && is_array($info['binaries']) ? $info['binaries'] : array();
    $binary = arduboy_pick_binary($binaries, $device);
    if ($binary === null || empty($binary['filename'])) return '"' . $path . '" has no binaries in info.json.';

    $hex = arduboy_find_entry($zip, $binary['filename']);
    if ($hex === false) return '"' . $path . '" is missing ' . $binary['filename'] . '.';

    // The data / save bins are shared between devices: use another binary's if this one names none.
    $dataName = !empty($binary['flashdata']) ? $binary['flashdata'] : '';
    $saveName = !empty($binary['flashsave']) ? $binary['flashsave'] : '';
    foreach ($binaries as $b) {
        if ($dataName === '' && !empty($b['flashdata'])) $dataName = $b['flashdata'];
        if ($saveName === '' && !empty($b['flashsave'])) $saveName = $b['flashsave'];
    }
    $data = $dataName === '' ? '' : arduboy_find_entry($zip, $dataName);
    $save = $saveName === '' ? '' : arduboy_find_entry($zip, $saveName);
    if ($data === false) return '"' . $path . '" is missing ' . $dataName . '.';
    if ($save === false) return '"' . $path . '" is missing ' . $saveName . '.';

    return array('info' => $info, 'binary' => $binary, 'hex' => $hex, 'data' => $data, 'save' => $save);
}

// Returns the decoded info.json of a package, or null.
function arduboy_read_info($path) {
    $zip = arduboy_open($path);
    if (is_string($zip)) return null;
    $json = arduboy_find_entry($zip, 'info.json');
    return arduboy_decode_info($json);
}

// Device names used in the .arduboy format for each Platforms.ID.
function arduboy_device_for_platform($platformId) {
    return ((int)$platformId == 4) ? 'ArduboyMini' : 'ArduboyFX';
}
?>
