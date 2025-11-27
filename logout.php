<?php
/**
 * Logout handler that can destroy a specific role session or all role sessions.
 * Usage: logout.php?role=OWNER  OR logout.php?role=STAFF
 * If no role is given, it will attempt to destroy both OWNER_SESS and STAFF_SESS.
 */

function destroy_session_by_name($name) {
    if (session_name() !== $name) {
        session_write_close();
        session_name($name);
    }
    session_start();

    // Unset session variables
    $_SESSION = array();

    // Remove session cookie if present
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }

    // Destroy session data
    session_destroy();
}

$role = isset($_GET['role']) ? strtoupper(trim($_GET['role'])) : '';
if ($role === 'OWNER') {
    destroy_session_by_name('OWNER_SESS');
} elseif ($role === 'STAFF') {
    destroy_session_by_name('STAFF_SESS');
} else {
    // No role specified — destroy both role sessions for a full logout
    destroy_session_by_name('OWNER_SESS');
    destroy_session_by_name('STAFF_SESS');
}

header('Location: login.php');
exit();

?>
