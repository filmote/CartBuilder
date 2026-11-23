<?php

session_start();

require_once 'ReadCreds.php';

$hostname     = '';
$username     = '';
$password     = '';
$databasename = '';

readCreds($hostname, $username, $password, $databasename);

  if (!$connection_result = mysqli_connect($hostname, $username, $password)) {
  	die('Error Connecting to MySQL Database: ' . mysqli_error($connection_result));
  }
  
  if (!$db_result = mysqli_select_db($connection_result, $databasename)) {
  	die('Error Selecting the MySQL Database: ' . mysqli_error($connection_result));
  }


$hex = $_GET['hex'];
$session = session_id();
$line = "";

// A game's 'hex' is either its build's hex file or, for a complete .arduboy upload, the title's ArduboyFile.
$query = "SELECT distinct ti.id, ti.likes, case when li.TitleID is null then 0 else 1 end as SessionFound FROM Titles ti inner join Builds bu on ti.id = bu.ID left join Likes li on ti.id = li.TitleID and li.SessionID = ? where bu.Hex = ? or ti.ArduboyFile = ?";

$stmt = mysqli_prepare($connection_result, $query) or die ( "Sql error : " . mysqli_error($connection_result));
mysqli_stmt_bind_param($stmt, "sss", $session, $hex, $hex);
mysqli_stmt_execute($stmt) or die ( "Sql error : " . mysqli_stmt_error($stmt));
mysqli_stmt_bind_result($stmt, $rowId, $rowLikes, $rowFound);
while (mysqli_stmt_fetch($stmt))
{
    $line = $rowId.";".$rowLikes.";".$rowFound;
}
mysqli_stmt_close($stmt);
echo $line;

?>