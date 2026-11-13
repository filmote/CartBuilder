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

$hostname     = str_replace(array('.', ' ', "\n", "\t", "\r"), '', $hostname);
$username     = str_replace(array('.', ' ', "\n", "\t", "\r"), '', $username);
$password     = str_replace(array('.', ' ', "\n", "\t", "\r"), '', $password);
$databasename = str_replace(array('.', ' ', "\n", "\t", "\r"), '', $databasename);

if (!$connection_result = mysqli_connect($hostname, $username, $password)) {
    die('Error Connecting to MySQL Database: ' . mysqli_connect_error());
}

if (!$db_result = mysqli_select_db($connection_result, $databasename)) {
    die('Error Selecting the MySQL Database: ' . mysqli_error($connection_result));
}
$connection_result->set_charset("utf8mb4");

// ---- Search + sort parameters (GET, so sort links keep the search) ----
$crit = trim($_GET['crit'] ?? '');

// Whitelist of sortable columns: key => ORDER BY expression (without direction)
$sort_columns = [
    'author' => ['Author', 'Date'],     // primary, then tie-breaker
    'title'  => ['Title',  'Author'],
    'year'   => ['Date',   'Author'],
];

$sort = $_GET['sort'] ?? 'author';
if (!isset($sort_columns[$sort])) {
    $sort = 'author';
}
$dir = (($_GET['dir'] ?? 'asc') === 'desc') ? 'desc' : 'asc';

// Built only from the whitelist above, so safe to put in the SQL
$order_by = $sort_columns[$sort][0] . ' ' . strtoupper($dir) . ', ' . $sort_columns[$sort][1];

// ---- Run the query up front so we can show a count ----
if ($crit !== '') {
    $stmt = $connection_result->prepare(
        "SELECT Author, Title, Date FROM books
         WHERE MATCH(Author, Title) AGAINST (? IN BOOLEAN MODE)
         ORDER BY $order_by"
    );
    $search = $crit . '*';
    $stmt->bind_param('s', $search);
    $stmt->execute();
    $export = $stmt->get_result();
} else {
    $export = mysqli_query(
        $connection_result,
        "SELECT Author, Title, Date FROM books ORDER BY $order_by"
    ) or die("Sql error : " . mysqli_error($connection_result));
}

$book_count = $export->num_rows;

// Total number of books, ignoring any search filter
$total_result = mysqli_query($connection_result, "SELECT COUNT(*) FROM books")
    or die("Sql error : " . mysqli_error($connection_result));
$total_count = (int)mysqli_fetch_row($total_result)[0];

// Build a clickable column heading that toggles direction
function sort_link($label, $key, $current_sort, $current_dir, $crit) {
    $new_dir = ($key === $current_sort && $current_dir === 'asc') ? 'desc' : 'asc';
    $url = '?' . http_build_query(['crit' => $crit, 'sort' => $key, 'dir' => $new_dir]);
    $arrow = '';
    if ($key === $current_sort) {
        $arrow = $current_dir === 'asc' ? ' &#9650;' : ' &#9660;';
    }
    return '<a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($label) . '</a>' . $arrow;
}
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

        /* Sortable column headings */
        .sort-head a {
            color: inherit;
            text-decoration: none;
            font-weight: bold;
        }
        .sort-head a:hover {
            text-decoration: underline;
        }

        /* Style for all odd-numbered rows */
        tr:nth-child(odd) {
            background-color: #e7e7e7;
        }

        /* Style for all even-numbered rows */
        tr:nth-child(even) {
            background-color: #ffffff;
        }
    </style>
</head>
<body>
<form method="GET">
<input type="hidden" name="sort" value="<?= htmlspecialchars($sort) ?>" />
<input type="hidden" name="dir" value="<?= htmlspecialchars($dir) ?>" />

<div class="top-bar">
    <a href="Books_Add.php">+ Add Book</a>
    &nbsp;&nbsp;&nbsp;&nbsp;Search:&nbsp;&nbsp;<input type="textbox" id="crit" name="crit" placeholder="Search books..." value="<?= htmlspecialchars($crit) ?>" /> <input type="submit" id="searchBtn" value="<?= $crit !== '' ? 'Clear' : 'Search' ?>" />
    &nbsp;&nbsp;&nbsp;&nbsp;
    <span class="book-count">
    <?php if ($crit !== ''): ?>
        Showing <b><?= (int)$book_count ?></b> of <b><?= $total_count ?></b> books
    <?php else: ?>
        <b><?= $total_count ?></b> book<?= $total_count == 1 ? '' : 's' ?>
    <?php endif; ?>
    </span>
</div>
</form>

<table>
<tr class="sort-head">
    <td style="width: 250px;"><b><?= sort_link('Author', 'author', $sort, $dir, $crit) ?></b></td>
    <td style="width: 350px;"><b><?= sort_link('Title', 'title', $sort, $dir, $crit) ?></b></td>
    <td style="width: 90px; text-align:center;"><b><?= sort_link('Year', 'year', $sort, $dir, $crit) ?></b></td>
</tr>

<?php
$author_old = "";

while ($row = mysqli_fetch_row($export)) {
    $author = $row[0];

    // Only blank out repeated authors when sorted by author,
    // otherwise rows from the same author aren't adjacent.
    $hide_author = ($sort === 'author' && $author == $author_old);
?>
    <tr>
        <td><?= $hide_author ? '' : htmlspecialchars($row[0]) ?></td>
        <td><?= htmlspecialchars($row[1]) ?></td>
        <td style="width: 90px; text-align:center;"><?= htmlspecialchars($row[2]) ?></td>
    </tr>
<?php
    $author_old = $author;
}
?>

</table>

<script>
(function () {
    var box = document.getElementById('crit');
    var btn = document.getElementById('searchBtn');
    var original = <?= json_encode($crit, JSON_HEX_TAG | JSON_HEX_AMP) ?>;

    // Only relevant when a filter is currently applied
    if (original === '') return;

    // Editing the criteria turns "Clear" back into "Search"
    box.addEventListener('input', function () {
        btn.value = (box.value.trim() === original) ? 'Clear' : 'Search';
    });

    // In "Clear" mode, empty the box so the form submits with no criteria
    btn.addEventListener('click', function () {
        if (btn.value === 'Clear') {
            box.value = '';
        }
    });
})();
</script>

</body>
</html>