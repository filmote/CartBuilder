<?php
// Always fetch a fresh copy of this page (it carries JavaScript that changes)
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
session_start();

require_once 'ReadCreds.php';

$hostname     = '';
$username     = '';
$password     = '';
$databasename = '';

readCreds($hostname, $username, $password, $databasename);

// Create connection
$conn = new mysqli($hostname, $username, $password, $databasename);

// Check connection
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

$directories = array('Action', 'Application', 'Multi', 'Platformers', 'Puzzle', 'RPG', 'Racing', 'SSD1306', 'Shooter', 'Sports');

$title = "";
$platform = "";
$directory = "";
$message = "";

if (isset($_GET['titleId'])) {
    $title = $_GET["titleId"];
}

if (isset($_GET['platformId'])) {
    $platform = $_GET["platformId"];
}

if (isset($_GET['directory'])) {
    $directory = $_GET["directory"];
}

// Moves an uploaded file into $directory. Returns the stored path, or '' when no file was given.
function handleUpload($field, $extension, $directory, $required, &$errors) {
    if (!isset($_FILES[$field]) || $_FILES[$field]["name"] === "") {
        if ($required) $errors[] = "A ." . $extension . " file is required for " . $field . ".";
        return "";
    }
    $file = $_FILES[$field];
    $name = basename($file["name"]);
    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) != $extension) {
        $errors[] = "Only ." . $extension . " files are allowed for " . $field . ".";
        return "";
    }
    if ($file["error"] !== UPLOAD_ERR_OK) {
        $errors[] = "Upload of " . $name . " failed (error " . $file["error"] . ").";
        return "";
    }
    $path = $directory . "/" . $name;
    if (!move_uploaded_file($file["tmp_name"], $path)) {
        $errors[] = "Could not save " . $name . " to " . $directory . ".";
        return "";
    }
    return $path;
}

// Check if the form is submitted
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // Retrieve form data
    $title = $_POST["titleDropDown"];
    $platform = $_POST["platformDropDown"];
    $directory = $_POST["directoryDropDown"];
    $isAjax = isset($_POST["ajax"]);
    $errors = array();

    if (!in_array($directory, $directories, true)) {
        $errors[] = "Invalid directory.";
    } else {
        $pngFileName  = handleUpload("png_file",  "png", $directory, true,  $errors);
        $hexFileName  = handleUpload("hex_file",  "hex", $directory, true,  $errors);
        $bin1FileName = handleUpload("bin1_file", "bin", $directory, false, $errors);
        $bin2FileName = handleUpload("bin2_file", "bin", $directory, false, $errors);
    }

    if (count($errors) == 0) {
        $stmt = $conn->prepare("INSERT INTO Builds (id, platformId, image, hex, data, save) VALUES (?, ?, ?, ?, ?, ?)");
        if ($stmt === false) {
            $errors[] = "Error preparing statement: " . $conn->error;
        } else {
            $titleId = (int)$title;
            $platformId = (int)$platform;
            $stmt->bind_param("iissss", $titleId, $platformId, $pngFileName, $hexFileName, $bin1FileName, $bin2FileName);
            if (!$stmt->execute()) $errors[] = "Error: " . $stmt->error;
            $stmt->close();
        }
    }

    // Requests sent by the .arduboy loader just want a yes / no.
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(array('ok' => count($errors) == 0, 'errors' => $errors));
        $conn->close();
        exit();
    }

    if (count($errors) == 0) {
        if (isset($_POST['submitOnly'])) {
            // Redirect to another page with the ID as a parameter
            header("Location: CreateListDetail.php?titleId=" . urlencode($title) . "&platformID=" . urlencode($platform) . "&directory=" . urlencode($directory));
            exit();
        }
        $message = "Record inserted successfully";
    } else {
        $message = implode("<br>", array_map('htmlspecialchars', $errors));
    }
}

?>
<!DOCTYPE html>
<html>
<head>
    <title>Create Builds</title>
    <script src="jszip.min.js"></script>
    <script src="ArduboyPending.js?v=<?php echo @filemtime(__DIR__ . '/ArduboyPending.js'); ?>"></script>
    <script>
        function validateForm() {
            var pngFile = document.getElementById("png_file").value.toLowerCase();
            var hexFile = document.getElementById("hex_file").value.toLowerCase();
            var bin1File = document.getElementById("bin1_file").value.toLowerCase();
            var bin2File = document.getElementById("bin2_file").value.toLowerCase();

            // Check PNG file
            if (!pngFile.endsWith(".png")) {
                alert("Only PNG files are allowed for PNG file.");
                return false;
            }

            // Check HEX file
            if (!hexFile.endsWith(".hex")) {
                alert("Only HEX files are allowed for HEX file.");
                return false;
            }

            // Check BIN1 file (if provided)
            if (bin1File !== "" && !bin1File.endsWith(".bin")) {
                alert("Only BIN files are allowed for BIN1 file.");
                return false;
            }

            // Check BIN2 file (if provided)
            if (bin2File !== "" && !bin2File.endsWith(".bin")) {
                alert("Only BIN files are allowed for BIN2 file.");
                return false;
            }

            return true;
        }
    </script>    
</head>
<body>

<?php if ($message !== "") echo "<p>" . $message . "</p>"; ?>

<h2>Create Build</h2>
<form method="post" id="buildForm" action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>" enctype="multipart/form-data" onsubmit="return validateForm()">

<table border="0" style="border-spacing: 5px; vertical-align: top;">

    <tr><td>
    <label for="arduboyFile">Load from .arduboy:</label>
    </td><td>
    <input type="file" id="arduboyFile" accept=".arduboy,.zip">
    <div id="arduboyStatus" style="font-size: 12px; color: #666;"></div>
    </td></tr>
    
    <tr><td>
    <label for="dropdown">Title:</label>
    </td><td>
    <select name="titleDropDown" id="titleDropDown" required>
        <?php
        // Fetch values from the second table for the dropdown
        $lookupQuery = "SELECT ID, Title FROM Titles order by Title";
        $result = $conn->query($lookupQuery);

        if ($result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $selected = ($title == $row['ID'] ? 'selected' : '');
                echo "<option value='" . $row["ID"] . "' $selected>" . htmlspecialchars($row["Title"]) ."</option>";
            }
        }

        ?>
    </select><br>
    </td></tr>

    <tr><td>
    <label for="dropdown">Platform:</label>
    </td><td>
    <select name="platformDropDown" id="platformDropDown" required>
        <?php
        // Fetch values from the second table for the dropdown
        $lookupQuery = "SELECT ID, Platform FROM Platforms order by ID";
        $result = $conn->query($lookupQuery);

        if ($result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $selected = $platform == $row['ID'] ? 'selected' : '';
                echo "<option value='" . $row["ID"] . "' $selected>" . $row["Platform"] . "</option>";
            }
        }
        ?>
    </select><br>
    </td></tr>

    <tr><td>
    <label for="dropdown">Directory:</label>
    </td><td>
    <select name="directoryDropDown" id="directoryDropDown" required>
    <option value='Action' <?php echo ($directory == 'Action' ?'selected' : ''); ?> >Action</option>
    <option value='Application' <?php echo ($directory == 'Application' ?'selected' : ''); ?> >Application</option>
    <option value='Multi' <?php echo ($directory == 'Multi' ?'selected' : ''); ?> >Multi</option>
    <option value='Platformers' <?php echo ($directory == 'Platformers' ?'selected' : ''); ?> >Platformers</option>
    <option value='Puzzle' <?php echo ($directory == 'Puzzle' ?'selected' : ''); ?> >Puzzle</option>
    <option value='RPG' <?php echo ($directory == 'RPG' ?'selected' : ''); ?> >RPG</option>
    <option value='Racing' <?php echo ($directory == 'Racing' ?'selected' : ''); ?> >Racing</option>
    <option value='SSD1306' <?php echo ($directory == 'SSD1306' ?'selected' : ''); ?> >SSD1306</option>
    <option value='Shooter' <?php echo ($directory == 'Shooter' ?'selected' : ''); ?> >Shooter</option>
    <option value='Sports' <?php echo ($directory == 'Sports' ?'selected' : ''); ?> >Sports</option>
    </select><br>
    </td></tr>

    <tr><td>
    <label for="png_file">Upload PNG File (Mandatory):</label>
    </td><td>
    <input type="file" name="png_file" id="png_file" accept=".png" required><br>
    </td></tr>

    <tr><td>
    <label for="hex_file">Upload HEX File (Mandatory):</label>
    </td><td>
    <input type="file" name="hex_file" id="hex_file" accept=".hex" required><br>
    </td></tr>

    <tr><td>
    <label for="bin1_file">Upload data BIN File (Optional):</label>
    </td><td>
    <input type="file" name="bin1_file" id="bin1_file" accept=".bin"><br>
    </td></tr>

    <tr><td>
    <label for="bin2_file">Upload save BIN File (Optional):</label>
    </td><td>
    <input type="file" name="bin2_file" id="bin2_file" accept=".bin"><br>
    </td></tr>

    <tr><td>
    &nbsp;
    </td><td>
    &nbsp;
    </td></tr>

    <tr><td>
    <input type="submit" id="submitAnother" value="Insert Record + Add Another">
    </td><td>
    <input type="submit" id="submitOnly" name ="submitOnly" value="Insert Record">    
    </td></tr>

    <tr><td>
    <a href="<?php echo htmlspecialchars("CreateListDetail.php?titleId=" . urlencode($title) . "&platformID=" . urlencode($platform) . "&directory=" . urlencode($directory)); ?>">Skip to List Details</a>
    </td><td></td></tr>

</table>

</form>

<script>
// ---- Load a .arduboy file and fill in the build(s) ----
// info.json can hold several binaries (e.g. an ArduboyFX and an ArduboyMini hex). The first one is
// shown in the form; any others are inserted as extra builds when the form is submitted. The
// data / save .bin files are shared between devices, so a binary without its own uses the other's.
(function () {
  var PLATFORM_FOR_DEVICE = { 'arduboy': '1', 'arduboyfx': '1', 'arduboymini': '4' };   // Platforms.ID
  var titleFromUrl = <?php echo json_encode(isset($_GET['titleId']) ? $_GET['titleId'] : ''); ?>;

  var form = document.getElementById('buildForm');
  var status = document.getElementById('arduboyStatus');
  var extraBuilds = [];      // builds beyond the one shown in the form

  function fileList(file) {
    var dt = new DataTransfer();
    if (file) dt.items.add(file);
    return dt.files;
  }

  function findEntry(zip, name) {
    if (!name) return null;
    return zip.file(name) ||
           zip.file(new RegExp('(^|/)' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$', 'i'))
              .filter(function (f) { return f.name.indexOf('__MACOSX') !== 0; })[0] || null;
  }

  async function toFile(zip, name) {
    var entry = findEntry(zip, name);
    if (!entry) return null;
    return new File([await entry.async('blob')], name.split('/').pop());
  }

  function firstOf(binaries, key) {
    for (var i = 0; i < binaries.length; i++) if (binaries[i][key]) return binaries[i][key];
    return '';
  }

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; });
  }

  async function load(file, source) {
    var zip = await JSZip.loadAsync(file);
    var infoEntry = findEntry(zip, 'info.json');
    if (!infoEntry) throw new Error('info.json not found in ' + file.name);
    var info = JSON.parse(await infoEntry.async('string'));
    var binaries = info.binaries || [];
    if (binaries.length == 0) throw new Error('info.json has no binaries');

    var sharedData  = firstOf(binaries, 'flashdata');
    var sharedSave  = firstOf(binaries, 'flashsave');
    var sharedImage = firstOf(binaries, 'cartimage') ||
                      (info.screenshots && info.screenshots[0] && info.screenshots[0].filename) || '';

    var builds = [], skipped = [], seenPlatforms = {};
    for (var i = 0; i < binaries.length; i++) {
      var b = binaries[i];
      var device = b.device || 'ArduboyFX';
      var platformId = PLATFORM_FOR_DEVICE[device.toLowerCase()];
      if (!platformId)                { skipped.push(device + ' (unknown device)'); continue; }
      if (seenPlatforms[platformId])  { skipped.push(device + ' (platform already used by ' + seenPlatforms[platformId] + ')'); continue; }
      if (!b.filename)                { skipped.push(device + ' (no hex file named)'); continue; }

      var build = {
        device: device,
        platformId: platformId,
        hex:  await toFile(zip, b.filename),
        png:  await toFile(zip, b.cartimage || sharedImage),
        data: await toFile(zip, b.flashdata || sharedData),
        save: await toFile(zip, b.flashsave || sharedSave)
      };
      if (!build.hex) { skipped.push(device + ' (' + b.filename + ' missing from file)'); continue; }
      if (!build.png) { skipped.push(device + ' (no png in file)'); continue; }
      if (builds.some(function (x) { return x.hex.name.toLowerCase() == build.hex.name.toLowerCase(); })) {
        // Both would be saved to the same path in the directory and one would overwrite the other
        skipped.push(device + ' (hex ' + build.hex.name + ' has the same name as another build)'); continue;
      }
      seenPlatforms[platformId] = device;
      builds.push(build);
    }
    if (builds.length == 0) throw new Error('No usable builds found. ' + skipped.join('; '));

    // Show the first build in the form
    var first = builds[0];
    document.getElementById('platformDropDown').value = first.platformId;
    document.getElementById('directoryDropDown').value = 'Action';
    document.getElementById('png_file').files  = fileList(first.png);
    document.getElementById('hex_file').files  = fileList(first.hex);
    document.getElementById('bin1_file').files = fileList(first.data);
    document.getElementById('bin2_file').files = fileList(first.save);

    // If we didn't arrive from CreateTitle, try to pick the title by name
    var wanted = (info.title || binaries[0].title || '').trim().toLowerCase();
    if (!titleFromUrl && wanted) {
      var opts = document.getElementById('titleDropDown').options;
      for (var j = 0; j < opts.length; j++) {
        if (opts[j].text.trim().toLowerCase() == wanted) { opts[j].selected = true; break; }
      }
    }

    extraBuilds = builds.slice(1);

    var html = 'Loaded ' + escapeHtml(file.name) + (source ? ' ' + escapeHtml(source) : '') + ' - ' + builds.length + ' build' + (builds.length > 1 ? 's' : '') + ' will be inserted:<br>';
    builds.forEach(function (bd, k) {
      html += '&bull; ' + escapeHtml(bd.device) + ': ' + escapeHtml(bd.hex.name) +
              (bd.data ? ', ' + escapeHtml(bd.data.name) : '') + (bd.save ? ', ' + escapeHtml(bd.save.name) : '') +
              (k == 0 ? ' (shown below)' : '') + '<br>';
    });
    if (skipped.length) html += '<span style="color:#b00">Skipped: ' + escapeHtml(skipped.join('; ')) + '</span><br>';
    html += 'Please check the title and values before inserting.';
    status.innerHTML = html;
  }

  document.getElementById('arduboyFile').addEventListener('change', async function () {
    var file = this.files[0];
    if (!file) return;
    status.textContent = 'Reading...';
    extraBuilds = [];
    try {
      await load(file);
    } catch (err) {
      console.error(err);
      status.textContent = '';
      alert('Could not read .arduboy file: ' + err.message);
    }
  });

  async function postBuild(formData) {
    formData.set('ajax', '1');
    var res = await fetch(form.action, { method: 'POST', body: formData });
    var result;
    try { result = await res.json(); } catch (e) { throw new Error('Unexpected response from server (HTTP ' + res.status + ')'); }
    if (!result.ok) throw new Error(result.errors.join('\n'));
  }

  // Arrived from CreateTitle.php with a .arduboy file? Load it straight away.
  if (typeof ArduboyPending === 'undefined') {
    status.innerHTML = '<span style="color:#b00">ArduboyPending.js did not load, so a .arduboy file from Create Title cannot be used. Has it been uploaded next to this page?</span>';
  } else if (titleFromUrl) {
    ArduboyPending.load(titleFromUrl).then(function (file) {
      if (!file) return;
      status.textContent = 'Reading...';
      return load(file, '(from Create Title)');
    }).catch(function (err) {
      console.error(err);
      status.textContent = '';
      alert('Could not read the .arduboy file from Create Title: ' + err.message);
    });
  }

  // With a single build the normal form submit is used. With extra builds, send each one in turn.
  // Either way the file handed over from CreateTitle is forgotten first, so it can't be inserted twice.
  var resubmitting = false;
  form.addEventListener('submit', async function (ev) {
    if (resubmitting || ev.defaultPrevented) return;
    ev.preventDefault();
    if (extraBuilds.length == 0) {
      try { if (typeof ArduboyPending !== 'undefined') await ArduboyPending.clear(); } catch (e) { console.error(e); }
      resubmitting = true;
      form.requestSubmit(ev.submitter);       // keeps which button was pressed
      return;
    }
    if (!validateForm()) return;

    var submitOnly = ev.submitter && ev.submitter.id == 'submitOnly';
    var buttons = form.querySelectorAll('input[type=submit]');
    buttons.forEach(function (b) { b.disabled = true; });

    var done = 0;
    try {
      // Build 1: exactly what is in the form (so any manual changes are kept)
      await postBuild(new FormData(form));
      done++;

      // Remaining builds: same title / directory, their own platform and files
      for (var i = 0; i < extraBuilds.length; i++) {
        var bd = extraBuilds[i];
        var fd = new FormData(form);
        fd.set('platformDropDown', bd.platformId);
        fd.set('png_file', bd.png, bd.png.name);
        fd.set('hex_file', bd.hex, bd.hex.name);
        if (bd.data) fd.set('bin1_file', bd.data, bd.data.name); else fd.delete('bin1_file');
        if (bd.save) fd.set('bin2_file', bd.save, bd.save.name); else fd.delete('bin2_file');
        await postBuild(fd);
        done++;
      }

      try { if (typeof ArduboyPending !== 'undefined') await ArduboyPending.clear(); } catch (e) { console.error(e); }

      var titleId   = document.getElementById('titleDropDown').value;
      var platform  = document.getElementById('platformDropDown').value;
      var directory = document.getElementById('directoryDropDown').value;
      if (submitOnly) {
        window.location = 'CreateListDetail.php?titleId=' + encodeURIComponent(titleId) +
                          '&platformID=' + encodeURIComponent(platform) + '&directory=' + encodeURIComponent(directory);
      } else {
        alert(done + ' builds inserted.');
        window.location = 'CreateBuild.php?titleId=' + encodeURIComponent(titleId) + '&directory=' + encodeURIComponent(directory);
      }
    } catch (err) {
      console.error(err);
      alert('Inserted ' + done + ' of ' + (extraBuilds.length + 1) + ' builds, then failed:\n' + err.message);
      buttons.forEach(function (b) { b.disabled = false; });
    }
  });
})();
</script>

<?php
// Close the database connection
$conn->close();
?>

</body>
</html>