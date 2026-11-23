<?php
// Always fetch a fresh copy of this page (it carries JavaScript that changes)
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
?>
<!DOCTYPE html>
<html>
<head>
    <title>Create Title</title>
    <script src="jszip.min.js"></script>
    <script src="ArduboyPending.js?v=<?php echo @filemtime(__DIR__ . '/ArduboyPending.js'); ?>"></script>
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

<?php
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

// Check if the form is submitted
if ($_SERVER["REQUEST_METHOD"] == "POST") {


    $id = $_POST["id"];
    $title = $_POST["title"];
    $description = $_POST["description"];
    $developer = $_POST["developer"];
    $version = $_POST["version"];
    $website = $_POST["website"];
    $source = $_POST["source"];
    $eStart = $_POST["eStart"];
    $eEnd = $_POST["eEnd"];
    $eHash = $_POST["eHash"];


    // Insert using a prepared statement so quotes in the values can't break (or inject into) the SQL
    $sql = "INSERT INTO Titles (ID, Title, Developer, Version, Website, Source, EEPROM_Start, EEPROM_End, EEPROM_Hash, Description, Likes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)";
    $stmt = $conn->prepare($sql);

    if ($stmt === false) {
        echo "Error preparing statement: " . htmlspecialchars($conn->error);
    } else {
        $id = (int)$id;
        $stmt->bind_param("isssssssss", $id, $title, $developer, $version, $website, $source, $eStart, $eEnd, $eHash, $description);

        if ($stmt->execute()) {
            $stmt->close();

            // Redirect to another page with the ID as a parameter
            header("Location: CreateBuild.php?titleId=$id");
            exit();

        } else {
            echo "Error: " . htmlspecialchars($stmt->error);
            $stmt->close();
        }
    }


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

<h2>Create Title</h2>
<form method="post" id="titleForm" onsubmit="return validateForm()" action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>">

<table border="0" style="border-spacing: 5px; vertical-align: top;">
    <tr><td>
    <label for="arduboyFile">Load from .arduboy:</label>
    </td><td>
    <input type="file" id="arduboyFile" accept=".arduboy,.zip">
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
var loadedArduboyFile = null;

document.getElementById('arduboyFile').addEventListener('change', async function () {
  var status = document.getElementById('arduboyStatus');
  var file = this.files[0];
  loadedArduboyFile = null;
  if (!file) return;
  status.textContent = 'Reading...';

  try {
    var zip = await JSZip.loadAsync(file);
    var entry = zip.file('info.json') ||
                zip.file(/(^|\/)info\.json$/i).filter(function (f) { return f.name.indexOf('__MACOSX') !== 0; })[0];
    if (!entry) throw new Error('info.json not found in ' + file.name);
    var info = JSON.parse(await entry.async('string'));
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

    loadedArduboyFile = file;
    status.textContent = 'Loaded ' + file.name + ' - please check the values before inserting. It will also be used on the Create Build page.';
  } catch (err) {
    console.error(err);
    status.textContent = '';
    alert('Could not read .arduboy file: ' + err.message);
  }
});

// Keep the loaded .arduboy file for CreateBuild.php (it is picked up there for this title ID).
document.getElementById('titleForm').addEventListener('submit', async function (ev) {
  if (ev.defaultPrevented) return;           // validateForm() rejected it
  ev.preventDefault();
  var form = this;
  try {
    if (typeof ArduboyPending === 'undefined') throw new Error('ArduboyPending.js did not load - has it been uploaded next to this page?');
    if (loadedArduboyFile) await ArduboyPending.save(loadedArduboyFile, document.getElementById('id').value);
    else await ArduboyPending.clear();       // don't let an older file get picked up
  } catch (err) {
    console.error('Could not keep .arduboy file for the build page', err);
    if (loadedArduboyFile) alert('The title will be saved, but the .arduboy file could not be passed to the Create Build page:\n' + err.message);
  }
  form.submit();                             // submit() skips these handlers, so no loop
});
</script>

<?php
// Close the database connection
$conn->close();
?>

</body>
</html>