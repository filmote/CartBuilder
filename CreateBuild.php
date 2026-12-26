<?php
require_once 'AdminAuth.php';
require_admin();
// Always fetch a fresh copy of this page (it carries JavaScript that changes)
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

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

    // Titles with a complete .arduboy only need an image: hex / data / save come from the package.
    $titleArduboy = "";
    $lookup = $conn->prepare("SELECT coalesce(ArduboyFile, '') FROM Titles WHERE ID = ?");
    $titleIdLookup = (int)$title;
    $lookup->bind_param("i", $titleIdLookup);
    $lookup->execute();
    $lookup->bind_result($titleArduboy);
    $lookup->fetch();
    $lookup->close();

    $pngFileName = $hexFileName = $bin1FileName = $bin2FileName = "";
    if (!in_array($directory, $directories, true)) {
        $errors[] = "Invalid directory.";
    } else {
        $pngFileName  = handleUpload("png_file",  "png", $directory, true,  $errors);
        if ($titleArduboy == "") {
            $hexFileName  = handleUpload("hex_file",  "hex", $directory, true,  $errors);
            $bin1FileName = handleUpload("bin1_file", "bin", $directory, false, $errors);
            $bin2FileName = handleUpload("bin2_file", "bin", $directory, false, $errors);
        }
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

            // Check HEX file (not needed when the title has a complete .arduboy)
            var usesArduboy = document.getElementById("hex_row").style.display == "none";
            if (!usesArduboy && !hexFile.endsWith(".hex")) {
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
    <label for="dropdown">Title:</label>
    </td><td>
    <select name="titleDropDown" id="titleDropDown" required>
        <?php
        // Fetch values from the second table for the dropdown
        $lookupQuery = "SELECT ID, Title, coalesce(ArduboyFile, '') as ArduboyFile FROM Titles order by Title";
        $result = $conn->query($lookupQuery);

        if ($result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $selected = ($title == $row['ID'] ? 'selected' : '');
                echo "<option value='" . $row["ID"] . "' data-arduboy='" . htmlspecialchars($row["ArduboyFile"], ENT_QUOTES) . "' $selected>" . htmlspecialchars($row["Title"]) ."</option>";
            }
        }

        ?>
    </select><br>
    <div id="arduboyStatus" style="font-size: 12px; color: #666; max-width: 480px;"></div>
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

    <tr id="hex_row"><td>
    <label for="hex_file">Upload HEX File (Mandatory):</label>
    </td><td>
    <input type="file" name="hex_file" id="hex_file" accept=".hex" required><br>
    </td></tr>

    <tr id="bin1_row"><td>
    <label for="bin1_file">Upload data BIN File (Optional):</label>
    </td><td>
    <input type="file" name="bin1_file" id="bin1_file" accept=".bin"><br>
    </td></tr>

    <tr id="bin2_row"><td>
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
// ---- Titles with a complete .arduboy ----
// The package was uploaded on Create Title and is kept intact, so builds only need an image.
// Its info.json can name several devices (e.g. ArduboyFX and ArduboyMini): one build is set up per
// device. The first is shown in the form; the others are inserted too when the form is submitted.
(function () {
  var PLATFORM_FOR_DEVICE = { 'arduboy': '1', 'arduboyfx': '1', 'arduboymini': '4' };   // Platforms.ID

  var form = document.getElementById('buildForm');
  var titleSelect = document.getElementById('titleDropDown');
  var status = document.getElementById('arduboyStatus');
  var extraBuilds = [];      // builds beyond the one shown in the form
  var loadToken = 0;         // ignores slow loads for a title that is no longer selected

  function fileList(file) {
    var dt = new DataTransfer();
    if (file) dt.items.add(file);
    return dt.files;
  }

  function findEntry(zip, name) {
    if (!name) return null;
    var exact = zip.file(name);
    if (exact) return exact;
    var base = name.split('/').pop().toLowerCase();
    return zip.filter(function (path) {
      return path.indexOf('__MACOSX') !== 0 && path.split('/').pop().toLowerCase() === base;
    })[0] || null;
  }

  async function toFile(zip, name) {
    var entry = findEntry(zip, name);
    if (!entry) return null;
    return new File([await entry.async('blob')], name.split('/').pop(), { type: 'image/png' });
  }

  function firstOf(binaries, key) {
    for (var i = 0; i < binaries.length; i++) if (binaries[i][key]) return binaries[i][key];
    return '';
  }

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; });
  }

  function showHexRows(show) {
    ['hex_row', 'bin1_row', 'bin2_row'].forEach(function (id) {
      document.getElementById(id).style.display = show ? '' : 'none';
    });
    document.getElementById('hex_file').required = show;
    if (!show) ['hex_file', 'bin1_file', 'bin2_file'].forEach(function (id) { document.getElementById(id).value = ''; });
  }

  async function loadPackage(path, token) {
    var res = await fetch(path, { cache: 'no-store' });
    if (!res.ok) throw new Error('Could not fetch ' + path + ' (HTTP ' + res.status + ')');
    var zip = await JSZip.loadAsync(await res.arrayBuffer());
    if (token !== loadToken) return;

    var infoEntry = findEntry(zip, 'info.json');
    if (!infoEntry) throw new Error('info.json not found in ' + path);
    var info = JSON.parse((await infoEntry.async('string')).replace(/^\uFEFF/, ''));
    var binaries = info.binaries || [];
    var sharedImage = firstOf(binaries, 'cartimage') ||
                      (info.screenshots && info.screenshots[0] && info.screenshots[0].filename) || '';

    var builds = [], skipped = [], seenPlatforms = {};
    for (var i = 0; i < binaries.length; i++) {
      var b = binaries[i];
      var device = b.device || 'ArduboyFX';
      var platformId = PLATFORM_FOR_DEVICE[device.toLowerCase()];
      if (!platformId)               { skipped.push(device + ' (unknown device)'); continue; }
      if (seenPlatforms[platformId]) { skipped.push(device + ' (platform already used by ' + seenPlatforms[platformId] + ')'); continue; }
      var png = await toFile(zip, b.cartimage || sharedImage);
      seenPlatforms[platformId] = device;
      builds.push({ device: device, platformId: platformId, png: png });
    }
    if (token !== loadToken) return;
    if (builds.length == 0) throw new Error('No usable devices in ' + path + '. ' + skipped.join('; '));

    // Show the first build in the form; images go in the same directory as the package
    var first = builds[0];
    document.getElementById('platformDropDown').value = first.platformId;
    document.getElementById('directoryDropDown').value = path.split('/')[0] || 'Action';
    document.getElementById('png_file').files = fileList(first.png);
    extraBuilds = builds.slice(1).filter(function (bd) { return bd.png; });

    var html = 'Using ' + escapeHtml(path) + ' - no hex or bin files needed. ' + builds.length + ' build' + (builds.length > 1 ? 's' : '') + ' will be inserted:<br>';
    builds.forEach(function (bd, k) {
      html += '&bull; ' + escapeHtml(bd.device) + (bd.png ? ' with image ' + escapeHtml(bd.png.name) : ' - <span style="color:#b00">no image in the package, choose one below</span>') +
              (k == 0 ? ' (shown below)' : '') + '<br>';
    });
    if (skipped.length) html += '<span style="color:#b00">Skipped: ' + escapeHtml(skipped.join('; ')) + '</span><br>';
    status.innerHTML = html;
  }

  async function onTitleChange() {
    var token = ++loadToken;
    extraBuilds = [];
    var option = titleSelect.options[titleSelect.selectedIndex];
    var path = option ? option.getAttribute('data-arduboy') : '';

    if (!path) {
      showHexRows(true);
      status.textContent = '';
      return;
    }
    showHexRows(false);
    status.textContent = 'Reading ' + path + '...';
    try {
      await loadPackage(path, token);
    } catch (err) {
      console.error(err);
      if (token !== loadToken) return;
      status.innerHTML = '<span style="color:#b00">' + escapeHtml(err.message) + '</span><br>Choose the image yourself; no hex or bin files are needed.';
    }
  }

  titleSelect.addEventListener('change', onTitleChange);
  onTitleChange();

  async function postBuild(formData) {
    formData.set('ajax', '1');
    var res = await fetch(form.action, { method: 'POST', body: formData });
    var result;
    try { result = await res.json(); } catch (e) { throw new Error('Unexpected response from server (HTTP ' + res.status + ')'); }
    if (!result.ok) throw new Error(result.errors.join('\n'));
  }

  // With a single build the normal form submit is used. With extra builds, send each one in turn.
  form.addEventListener('submit', async function (ev) {
    if (extraBuilds.length == 0 || ev.defaultPrevented) return;
    ev.preventDefault();

    var submitOnly = ev.submitter && ev.submitter.id == 'submitOnly';
    var buttons = form.querySelectorAll('input[type=submit]');
    buttons.forEach(function (b) { b.disabled = true; });

    var done = 0;
    try {
      // Build 1: exactly what is in the form (so any manual changes are kept)
      await postBuild(new FormData(form));
      done++;

      // Remaining builds: same title / directory, their own platform and image
      for (var i = 0; i < extraBuilds.length; i++) {
        var bd = extraBuilds[i];
        var fd = new FormData(form);
        fd.set('platformDropDown', bd.platformId);
        fd.set('png_file', bd.png, bd.png.name);
        await postBuild(fd);
        done++;
      }

      var titleId   = titleSelect.value;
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