<?php

session_start();

require_once 'ReadCreds.php';

    $hostname     = '';
    $username     = '';
    $password     = '';
    $databasename = '';


    $myfile = fopen("mypasswdfile", "r") or die("Unable to open file!");
    $hostname = fgets($myfile);
    $username = fgets($myfile);
    $password = fgets($myfile);
    $databasename = 'blogging_books';
    fclose($myfile);

    $hostname = str_replace(array('.', ' ', "\n", "\t", "\r"), '', $hostname);
    $username = str_replace(array('.', ' ', "\n", "\t", "\r"), '', $username);
    $password = str_replace(array('.', ' ', "\n", "\t", "\r"), '', $password);
    $databasename = str_replace(array('.', ' ', "\n", "\t", "\r"), '', $databasename);

    // // Create connection
    // $conn = new mysqli($hostname, $username, $password, $databasename);

    // // Check connection
    // if ($conn->connect_error) {
    //     die("Connection failed: " . $conn->connect_error);
    // }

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
    </style>
</head>
<body>

<h2>Add New Book</h2>

<form method="POST">
    <input type="text" name="title" placeholder="Book Title" required>
    <input type="text" name="author" placeholder="Author">
    <input type="text" name="date" placeholder="Date">

    <button type="submit" name="submit">Save Book</button>
</form>

<?php

if (isset($_POST['title'])) {
    // Create connection
    $conn = new mysqli($hostname, $username, $password, $databasename);

    // Check connection
    if ($conn->connect_error) {
        die("Connection failed: " . $conn->connect_error);
    }
    //die("Connection failed: " . $_POST['title'] . $_POST['author'] . $_POST['date']);
$sql = "INSERT INTO books (title, author,date) VALUES ('" . $_POST['title'] . "','" . $_POST['author'] . "'," . $_POST['date'] .")";

if ($conn->query($sql) === TRUE) {
    if(isset($_POST['submit'])) {

        header("Location: Books.php");
    } else {
        echo "Error: " . $sql . "<br>" . $conn->error;
    }

    
}
}
?>

</body>
</html>