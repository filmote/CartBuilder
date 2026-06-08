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


if (!$connection_result = mysqli_connect($hostname, $username, $password)) {
  	die('Error Connecting to MySQL Database: ' . mysqli_error($connection_result));
}
  
if (!$db_result = mysqli_select_db($connection_result, $databasename)) {
  	die('Error Selecting the MySQL Database: ' . mysqli_error($connection_result));
}
$connection_result->set_charset("utf8mb4")
?>

<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Books</title>
    <style>
        body {
            font-family: Arial;
            margin: 40px;
            background: #f5f5f5;
        }

        .top-bar {
            margin-bottom: 20px;
        }

        .top-bar a {
            padding: 10px 15px;
            background: black;
            color: white;
            text-decoration: none;
        }

        .book-list {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 20px;
        }
/* Style for all odd-numbered rows */
tr:nth-child(odd) {
    background-color: #e7e7e7; /* Light gray background */
}

/* Style for all even-numbered rows */
tr:nth-child(even) {
    background-color: #ffffff; /* White background (optional if default is white) */
}
    </style>
</head>
<body>
<form method="POST">

<div class="top-bar">
    <a href="Books_Add.php">+ Add Book</a>
    &nbsp;&nbsp;&nbsp;&nbsp;Search:&nbsp;&nbsp;<input type="textbox" id="crit" name="crit" placeholder="Search books..." /> <input type="submit" value="Search" />
</div>
    </form>

<table>
<tr><td style="width: 250px;"><b>Author</b></td><td style="width: 350px;"><b>Title</b></td><td style="width: 90px; text-align:center;"><b>Year</b></td></tr>

<?php

$query = "SELECT Author,Title,Date FROM books order by Author,Date";
$author_old = "";

if (isset($_POST['crit']) && $_POST['crit'] != "") {
$query = "SELECT Author, Title, Date FROM books WHERE MATCH(Author, Title) AGAINST ('" . $_POST['crit'] . "*' IN BOOLEAN MODE) ORDER BY Author, Date;";
// die($query);
}

$export = mysqli_query ( $connection_result, $query ) or die ( "Sql error : " . mysqli_error($connection_result));

while( $row = mysqli_fetch_row( $export ) ) {
    $author = $row[0];
    $title = $row[1];
    $year = $row[2];

    if ($author == $author_old) {
?>
    <tr>

        <td ></td>
        <td><?= htmlspecialchars($row[1]) ?></td>
        <td style="width: 90px; text-align:center;"><?= htmlspecialchars($row[2]) ?></td>
    </div>
<?php 
    }
    else {
?>
    <tr>

        <td ><?= htmlspecialchars($row[0]) ?></td>
        <td><?= htmlspecialchars($row[1]) ?></td>
        <td style="width: 90px; text-align:center;"><?= htmlspecialchars($row[2]) ?></td>
    </div>
<?php 
    }
    $author_old = $author;
} 
?>

</table>

</body>
</html>