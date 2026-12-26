<?php
require_once 'AdminAuth.php';
require_admin();

// Reads the server / user / password from mypasswdfile; the database is always blogging_books.
$myfile = fopen("mypasswdfile", "r") or die("Unable to open file!");
$hostname = str_replace(array('.', ' ', "\n", "\t", "\r"), '', fgets($myfile));
$username = str_replace(array('.', ' ', "\n", "\t", "\r"), '', fgets($myfile));
$password = str_replace(array('.', ' ', "\n", "\t", "\r"), '', fgets($myfile));
$databasename = 'blogging_books';
fclose($myfile);

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['title'])) {
    $title  = trim((string)$_POST['title']);
    $author = trim((string)($_POST['author'] ?? ''));
    $date   = trim((string)($_POST['date'] ?? ''));

    if ($title === '') {
        $error = 'A title is required.';
    } else {
        mysqli_report(MYSQLI_REPORT_OFF);
        $conn = new mysqli($hostname, $username, $password, $databasename);
        if ($conn->connect_error) {
            $error = 'Connection failed: ' . $conn->connect_error;
        } else {
            // Prepared statement: quotes in a title or author can't break (or inject into) the SQL
            $stmt = $conn->prepare("INSERT INTO books (title, author, date) VALUES (?, ?, ?)");
            $dateValue = $date === '' ? null : $date;
            if ($stmt && $stmt->bind_param("sss", $title, $author, $dateValue) && $stmt->execute()) {
                header("Location: Books.php");
                exit();
            }
            $error = 'Error: ' . ($stmt ? $stmt->error : $conn->error);
        }
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Add Book</title>
    <style>
        body { font-family: Arial; margin: 40px; }
        form { max-width: 500px; }
        input, textarea {
            width: 100%;
            padding: 10px;
            margin: 8px 0;
        }
        button {
            padding: 10px 15px;
            background: black;
            color: white;
            border: none;
        }
        .error { color: #c0262d; margin-bottom: 10px; }
    </style>
</head>
<body>

<h2>Add New Book</h2>

<?php if ($error !== '') echo '<div class="error">' . htmlspecialchars($error) . '</div>'; ?>

<form method="POST">
    <input type="text" name="title" placeholder="Book Title" required value="<?php echo htmlspecialchars($_POST['title'] ?? ''); ?>">
    <input type="text" name="author" placeholder="Author" value="<?php echo htmlspecialchars($_POST['author'] ?? ''); ?>">
    <input type="text" name="date" placeholder="Date" value="<?php echo htmlspecialchars($_POST['date'] ?? ''); ?>">

    <button type="submit" name="submit">Save Book</button>
</form>

<p><a href="Books.php">Back to the list</a> &middot; <a href="?logout=1">Log out</a></p>

</body>
</html>
