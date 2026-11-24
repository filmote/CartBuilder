<?php

require_once 'Cart_LikesCommon.php';

// Record the like. The (TitleID, SessionID) primary key means a session can only like a title once:
// INSERT IGNORE adds nothing if it already has, and then the count is left alone.
if (likes_exec($conn, "INSERT IGNORE INTO Likes (TitleID, SessionID) VALUES (?, ?)", "is", $titleId, $session) > 0) {
    likes_exec($conn, "UPDATE Titles SET likes = coalesce(likes, 0) + 1 WHERE id = ?", "i", $titleId);
}

// Return the current status ..
likes_print_status($conn, $titleId, $session);
$conn->close();
?>
