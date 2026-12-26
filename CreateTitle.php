<?php
require_once 'AdminAuth.php';
require_admin();
// Always fetch a fresh copy of this page (it carries JavaScript that changes)
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

if (session_status() !== PHP_SESSION_ACTIVE) session_start();

require_once 'ReadCreds.php';
require_once 'ArduboyPackage.php';

// Where uploaded .arduboy packages are kept
const ARDUBOY_DIRECTORY = 'Action';

$message = "";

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

// Check if the form is submitted
if ($_SERVER["REQUEST_METHOD"] == "POST") {


    $id = (int)$_POST["id"];
    $title = $_POST["title"];
    // Store line breaks as <br/> like the existing descriptions; ';' and '"' would break the game lists
    $description = str_replace(array("\r\n", "\r", "\n"), "<br/>", trim($_POST["description"]));
    $description = str_replace(array(';', '"'), array(',', "'"), $description);
    $developer = $_POST["developer"];
    $version = $_POST["version"];
    $website = $_POST["website"];
    $source = $_POST["source"];
    $eStart = $_POST["eStart"];
    $eEnd = $_POST["eEnd"];
    $eHash = $_POST["eHash"];
    $arduboyFile = null;
    $errors = array();

    // Optional complete .arduboy package, kept intact in Action/
    if (isset($_FILES["arduboy_file"]) && $_FILES["arduboy_file"]["name"] !== "") {
        $upload = $_FILES["arduboy_file"];
        $name = basename($upload["name"]);
        $target = ARDUBOY_DIRECTORY . "/" . $name;
        if ($upload["error"] !== UPLOAD_ERR_OK) {
            $errors[] = "Upload of " . $name . " failed (error " . $upload["error"] . "). Large files may exceed the server's upload_max_filesize / post_max_size.";
        } elseif (strtolower(pathinfo($name, PATHINFO_EXTENSION)) != "arduboy") {
            $errors[] = "Only .arduboy files are allowed.";
        } elseif (is_string($zip = arduboy_open($upload["tmp_name"]))) {
            $errors[] = $name . " could not be read: " . $zip;
        } elseif (!($info = arduboy_read_info($upload["tmp_name"])) || empty($info["binaries"])) {
            $errors[] = $name . " is not a valid .arduboy file (no readable info.json with binaries).";
        } elseif (file_exists($target)) {
            $errors[] = $target . " already exists. Rename the file if it is a different game.";
        } elseif (!move_uploaded_file($upload["tmp_name"], $target)) {
            $errors[] = "Could not save " . $name . " to " . ARDUBOY_DIRECTORY . ".";
        } else {
            $arduboyFile = $target;
        }
    }

    if (count($errors) == 0) {
        // Insert using a prepared statement so quotes in the values can't break (or inject into) the SQL
        $sql = "INSERT INTO Titles (ID, Title, Developer, Version, Website, Source, EEPROM_Start, EEPROM_End, EEPROM_Hash, Description, ArduboyFile, Likes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)";
        $stmt = $conn->prepare($sql);

        if ($stmt === false) {
            $errors[] = "Error preparing statement: " . $conn->error;
        } else {
            $stmt->bind_param("issssssssss", $id, $title, $developer, $version, $website, $source, $eStart, $eEnd, $eHash, $description, $arduboyFile);

            if ($stmt->execute()) {
                $stmt->close();

                // Redirect to another page with the ID as a parameter
                header("Location: CreateBuild.php?titleId=$id");
                exit();
            }
            $errors[] = "Error: " . $stmt->error;
            $stmt->close();
        }
        if ($arduboyFile !== null) unlink($arduboyFile);   // don't leave an orphaned upload behind
    }

    $message = implode("<br>", array_map('htmlspecialchars', $errors));
}


$lookupQuery = "SELECT max(ID) + 1 as ID from Titles";
$result = $conn->query($lookupQuery);
$newID = 0;

if ($result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        $newID = $row["ID"];
    }
}

// Close the database connection
//$conn->close();

?>
<!DOCTYPE html>
<html>
<head>
    <title>Create Title</title>
    <script src="jszip.min.js"></script>
    <script>
    function validateForm() {
      var url1Input = document.getElementById('website');
      var url2Input = document.getElementById('source');
      var errorMessage = document.getElementById('errorMessage');

      if (url1Input.value === '' || validateUrl(url1Input.value)) {
      } else {
        // At least one URL is invalid
        alert('The wesite is not a valid URL.');
        return false;
      }
      if (url2Input.value === '' || validateUrl(url2Input.value)) {
      } else {
        // At least one URL is invalid
        alert('The source location is not a valid URL.');
        return false;
      }

      return true;
    }

    function validateUrl(url) {
      // Function to validate a single URL
      var urlRegex = /^(ftp|http|https):\/\/[^ "]+$/;
      return urlRegex.test(url);
    }
  </script>
</head>
<body>

<?php if ($message !== "") echo "<p>" . $message . "</p>"; ?>

<h2>Create Title</h2>
<form method="post" id="titleForm" enctype="multipart/form-data" onsubmit="return validateForm()" action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>">

<table border="0" style="border-spacing: 5px; vertical-align: top;">
    <tr><td>
    <label for="arduboyFile">.arduboy file (optional):</label>
    </td><td>
    <input type="file" id="arduboyFile" name="arduboy_file" accept=".arduboy">
    <span id="arduboyStatus" style="font-size: 12px; color: #666;"></span>
    </td></tr>

    <tr><td>
    <label for="id">ID:</label>
    </td><td>
    <input type="text" name="id" id="id" required value="<?php echo $newID; ?>"><br>
    </td></tr>

    <tr><td>
    <label for="title">Title:</label>
    </td><td>
    <input type="text" name="title" id="title" required><br>
    </td></tr>

    <tr><td>
    <label for="description">Description:</label>
    </td><td>
    <textarea name="description" id="description" rows="4" cols="50"></textarea><br>
    </td></tr>

    <tr><td>
    <label for="developer">Developer:</label>
    </td><td>
    <input type="text" name="developer" id="developer" required><br>
    </td></tr>

    <tr><td>
    <label for="version">Version:</label>
    </td><td>
    <input type="text" name="version" id="version" required><br>
    </td></tr>

    <tr><td>
    <label for="website">Website:</label>
    </td><td>
    <input type="text" name="website" id="website"><br>
    </td></tr>

    <tr><td>
    <label for="source">Source:</label>
    </td><td>
    <input type="text" name="source" id="source"><br>
    </td></tr>

    <tr><td>
    <label for="eStart">EEPROM Start (blank, number, na):</label>
    </td><td>
    <input type="text" name="eStart" id="eStart"><br>
    </td></tr>

    <tr><td>
    <label for="eEnd">EEPROM_End (blank, number, na):</label>
    </td><td>
    <input type="text" name="eEnd" id="eEnd"><br>
    </td></tr>

    <tr><td>
    <label for="eHash">EEPROM_Hash (blank, 0, 1, na):</label>
    </td><td>
    <input type="text" name="eHash" id="eHash"><br>
    </td></tr>

    <tr><td>
    &nbsp;
    </td><td>
    &nbsp;
    </td></tr>

    <tr><td colspan="2">
    <input type="submit" value="Insert Record">
    </td></tr>
</table>


</form>

<script>
// Read info.json from a selected .arduboy file and populate the form fields.
document.getElementById('arduboyFile').addEventListener('change', async function () {
  var status = document.getElementById('arduboyStatus');
  var file = this.files[0];
  if (!file) return;
  status.textContent = 'Reading...';

  try {
    var zip = await JSZip.loadAsync(file);
    var entry = zip.file('info.json') ||
                zip.file(/(^|\/)info\.json$/i).filter(function (f) { return f.name.indexOf('__MACOSX') !== 0; })[0];
    if (!entry) throw new Error('info.json not found in ' + file.name);
    var info = JSON.parse((await entry.async('string')).replace(/^\uFEFF/, ''));
    var bin = (info.binaries && info.binaries[0]) || {};

    function set(id, value) {
      if (value === undefined || value === null || value === '') return;
      document.getElementById(id).value = value;
    }

    set('title',       info.title || bin.title);
    set('description', info.description);
    set('developer',   info.author);
    set('version',     info.version);
    set('website',     info.url);
    set('source',      info.sourceUrl);
    set('eStart',      info.start);
    set('eEnd',        info.end);
    if (info.hash !== undefined) set('eHash', (info.hash === true || info.hash == 1) ? '1' : '0');

    status.textContent = 'Loaded ' + file.name + ' - please check the values before inserting. The file is uploaded and kept as it is.';
  } catch (err) {
    console.error(err);
    status.textContent = '';
    alert('Could not read .arduboy file: ' + err.message);
  }
});

</script>

<?php
// Close the database connection
$conn->close();
?>

</body>
</html>