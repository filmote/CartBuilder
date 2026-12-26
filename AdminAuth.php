<?php
/* -------------------------------------------------------------------------------
   AdminAuth.php - passphrase gate for the admin pages (Create*.php etc.)

   Put these two lines at the very top of a page, before anything else:

       require_once 'AdminAuth.php';
       require_admin();

   The passphrase itself is never stored - only its hash, in AdminConfig.php.
   A successful login lasts ADMIN_SESSION_HOURS. Repeated wrong guesses from one
   IP address are locked out for a while. ?logout=1 on any admin page logs out.
------------------------------------------------------------------------------- */

require_once __DIR__ . '/AdminConfig.php';

const ADMIN_SESSION_HOURS = 12;
const ADMIN_MAX_FAILURES  = 5;              // wrong guesses allowed ...
const ADMIN_LOCKOUT_MINS  = 15;             // ... per IP address within this many minutes
const ADMIN_ATTEMPTS_FILE = __DIR__ . '/admin_attempts.json';   // blocked from the web by .htaccess

function admin_start_session() {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    // SameSite=Strict: other sites can't post to these pages using your login
    session_set_cookie_params(array(
        'lifetime' => 0, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Strict',
    ));
    session_start();
}

// ---- failed-attempt tracking (per IP, in a small JSON file) ----
function admin_attempts_load() {
    $data = is_file(ADMIN_ATTEMPTS_FILE) ? json_decode((string)file_get_contents(ADMIN_ATTEMPTS_FILE), true) : array();
    if (!is_array($data)) $data = array();
    $cutoff = time() - ADMIN_LOCKOUT_MINS * 60;
    foreach ($data as $ip => $times) {
        $data[$ip] = array_values(array_filter((array)$times, function ($t) use ($cutoff) { return $t > $cutoff; }));
        if (!$data[$ip]) unset($data[$ip]);
    }
    return $data;
}

function admin_attempts_save($data) {
    @file_put_contents(ADMIN_ATTEMPTS_FILE, json_encode($data), LOCK_EX);
}

function admin_client_ip() {
    return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
}

// ---- requests that expect JSON get a JSON answer instead of the login page ----
function admin_wants_json() {
    if (isset($_POST['action']) || isset($_POST['ajax'])) return true;
    if (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) return true;
    return basename($_SERVER['SCRIPT_NAME']) === 'CreateListDetail_Helper.php';
}

function admin_deny_json($message) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(array('ok' => false, 'errors' => array(array('step' => 5, 'field' => '', 'message' => $message))));
    exit();
}

// Stops the page with a login form unless the visitor is logged in.
function require_admin() {
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('X-Frame-Options: DENY');
    admin_start_session();

    if (isset($_GET['logout'])) {
        $_SESSION = array();
        session_regenerate_id(true);
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit();
    }

    if (!empty($_SESSION['cart_admin_until']) && $_SESSION['cart_admin_until'] > time()) return;   // logged in

    if (ADMIN_PASSPHRASE_HASH === '') {
        admin_login_page('The admin passphrase has not been set up yet. See AdminConfig.php.', false);
    }

    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_passphrase'])) {
        $ip = admin_client_ip();
        $attempts = admin_attempts_load();
        $failures = isset($attempts[$ip]) ? count($attempts[$ip]) : 0;

        if ($failures >= ADMIN_MAX_FAILURES) {
            $error = 'Too many wrong attempts. Try again in ' . ADMIN_LOCKOUT_MINS . ' minutes.';
        } elseif (password_verify((string)$_POST['admin_passphrase'], ADMIN_PASSPHRASE_HASH)) {
            unset($attempts[$ip]);
            admin_attempts_save($attempts);
            session_regenerate_id(true);
            $_SESSION['cart_admin_until'] = time() + ADMIN_SESSION_HOURS * 3600;
            header('Location: ' . $_SERVER['REQUEST_URI']);      // back to the page, as a normal GET
            exit();
        } else {
            $attempts[$ip][] = time();
            admin_attempts_save($attempts);
            usleep(800000);                                      // slow down guessing
            $left = ADMIN_MAX_FAILURES - $failures - 1;
            $error = $left > 0 ? 'Wrong passphrase.' : 'Too many wrong attempts. Try again in ' . ADMIN_LOCKOUT_MINS . ' minutes.';
        }
    } elseif (admin_wants_json()) {
        admin_deny_json('Your admin login has expired. Open the page in a new tab, log in, then try again - your entries here are kept.');
    }

    admin_login_page($error, true);
}

function admin_login_page($error, $showForm) {
    http_response_code(401);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Admin login</title>
<style>
  body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f3f4f7;
         font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #1d2433; }
  form { background: #fff; padding: 28px 32px; border-radius: 10px; width: 340px;
         box-shadow: 0 1px 2px rgba(16,24,40,.06), 0 4px 16px rgba(16,24,40,.06); }
  h1 { font-size: 19px; margin: 0 0 4px; }
  p { margin: 0 0 18px; color: #667085; font-size: 14px; }
  label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 5px; }
  input { width: 100%; box-sizing: border-box; padding: 9px 11px; border: 1px solid #cfd4de; border-radius: 7px; font: inherit; }
  input:focus { outline: none; border-color: #d61f69; box-shadow: 0 0 0 3px #fde8f0; }
  button { margin-top: 16px; width: 100%; padding: 10px; border: 0; border-radius: 7px; background: #d61f69; color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
  button:hover { background: #a3124d; }
  .err { background: #fdeaea; color: #c0262d; border-radius: 7px; padding: 8px 12px; font-size: 14px; margin-bottom: 14px; }
</style>
</head>
<body>
<form method="post" action="<?php echo htmlspecialchars($_SERVER['REQUEST_URI']); ?>">
  <h1>Cart admin</h1>
  <p>Enter the admin passphrase to continue.</p>
  <?php if ($error !== '') echo '<div class="err">' . htmlspecialchars($error) . '</div>'; ?>
  <?php if ($showForm) { ?>
  <label for="admin_passphrase">Passphrase</label>
  <input type="password" id="admin_passphrase" name="admin_passphrase" autocomplete="current-password" autofocus required>
  <button type="submit">Log in</button>
  <?php } ?>
</form>
</body>
</html>
<?php
    exit();
}
