<?php
/* -------------------------------------------------------------------------------
   Hash of the admin passphrase used by AdminAuth.php. Only the hash is stored.

   To set or change the passphrase, run this on your own computer:

       php -r 'echo password_hash(readline("Passphrase: "), PASSWORD_DEFAULT), "\n";'

   then paste the line it prints (starts with $2y$) between the single quotes
   below and upload this file. Until it is set, the admin pages stay locked.
------------------------------------------------------------------------------- */

const ADMIN_PASSPHRASE_HASH = '$2y$10$UDJp/zbPx.EwgNYZGIVdr.gXXB4inyXEZ5l86zLZoqm608nPddmwm';
