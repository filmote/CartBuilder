<?php

require_once 'Cart_LikesCommon.php';

// Remove the like, and only lower the count if there really was one to remove.
if (likes_exec($conn, "DELETE FROM Likes WHERE TitleID = ? AND SessionID = ?", "is", $titleId, $session) > 0) {
    likes_exec($conn, "UPDATE Titles SET likes = GREATEST(coalesce(likes, 0) - 1, 0) WHERE id = ?", "i", $titleId);
}

// Return the current status ..
likes_print_status($conn, $titleId, $session);
$conn->close();
?>
