<?php
// Use role-specific session for staff
session_name('STAFF_SESS');
session_start();
// Only staff can access
if (!isset($_SESSION['id']) || !isset($_SESSION['Role']) || $_SESSION['Role'] !== 'STAFF') {
    header('Location: ../login.php');
    exit();
}

include __DIR__ . '/../db_connect.php';

$userId = intval($_SESSION['id']);
$msg = '';
$errors = [];

// Fetch current user data
$stmt = $conn->prepare("SELECT id, username, name, email, image, password FROM users WHERE id = ? LIMIT 1");
$stmt->bind_param('i', $userId);
$stmt->execute();
$res = $stmt->get_result();
if ($res && $res->num_rows) {
    $user = $res->fetch_assoc();
} else {
    echo "User not found."; exit;
}
$stmt->close();

// Compute a reliable image URL for display. The DB may store a web path like
// '/cafe/uploads/staff/file.jpg' or just the filename. Try a few fallbacks
// so the <img> tag shows the avatar when the file exists on disk.
$imgUrl = '';
if (!empty($user['image'])) {
    $candidate = $user['image'];
    // If it's an absolute-looking web path, check file exists via DOCUMENT_ROOT
    if (strpos($candidate, '/') === 0) {
        $fs = $_SERVER['DOCUMENT_ROOT'] . $candidate;
        if (file_exists($fs)) {
            $imgUrl = $candidate;
        }
    }
    // If still empty, check uploads/staff by basename
    if (empty($imgUrl)) {
        $base = basename($candidate);
        $fs2 = dirname(__DIR__) . '/uploads/staff/' . $base;
        if (file_exists($fs2)) {
            $imgUrl = '/cafe/uploads/staff/' . $base;
        }
    }
    // Last resort: if candidate is a relative path already under uploads
    if (empty($imgUrl) && file_exists(dirname(__DIR__) . '/' . ltrim($candidate, '/'))) {
        $imgUrl = '/' . ltrim($candidate, '/');
    }
}
// If still no image, use placeholder
if (empty($imgUrl)) $imgUrl = '/cafe/bootstrap5/icons/person-circle.svg';

// Handle POST updates
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Basic CSRF could be added; for now trust session
    // Only treat name/email as an update candidate if they are present in POST.
    $name = array_key_exists('name', $_POST) ? trim($_POST['name']) : null;
    $email = array_key_exists('email', $_POST) ? trim($_POST['email']) : null;

    // Update only if name or email were provided in the POST (fields present)
    $didUpdate = false;
    if ($name !== null || $email !== null) {
        // If a specific field was omitted, use the existing DB value for that column
        $newName = ($name !== null) ? $name : $user['name'];
        $newEmail = ($email !== null) ? $email : $user['email'];

        // Validate provided values (only validate when not null)
        if ($name !== null && $newName === '') {
            $errors[] = 'Name cannot be empty.';
        }
        if ($email !== null && $newEmail !== '' && !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Invalid email address.';
        }

        if (empty($errors)) {
            $ustmt = $conn->prepare("UPDATE users SET name = ?, email = ? WHERE id = ?");
            if (!$ustmt) {
                $errors[] = 'DB error: ' . $conn->error;
            } else {
                $ustmt->bind_param('ssi', $newName, $newEmail, $userId);
                if (!$ustmt->execute()) {
                    $errors[] = 'Failed to update profile: ' . $ustmt->error;
                } else {
                    $msg = 'Profile updated successfully.';
                    $didUpdate = true;
                }
                $ustmt->close();
            }
        }
    }

    // Handle image upload (optional)
    if (!empty($_FILES['image']['name'])) {
        $up = $_FILES['image'];
        if ($up['error'] === UPLOAD_ERR_OK) {
            $allowed = ['image/jpeg','image/png','image/webp'];
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = finfo_file($finfo, $up['tmp_name']);
            finfo_close($finfo);
            if (!in_array($mime, $allowed)) {
                $errors[] = 'Invalid image type. Use JPG, PNG or WEBP.';
            } else {
                $uploadsDir = dirname(__DIR__) . '/uploads/staff/';
                if (!is_dir($uploadsDir)) @mkdir($uploadsDir, 0755, true);
                $ext = pathinfo($up['name'], PATHINFO_EXTENSION);
                $fileName = 'staff_' . $userId . '_' . time() . '.' . $ext;
                $dest = $uploadsDir . $fileName;
                if (move_uploaded_file($up['tmp_name'], $dest)) {
                    // update DB with new image path (web path)
                    $webPath = '/cafe/uploads/staff/' . $fileName;
                    $istmt = $conn->prepare("UPDATE users SET image = ? WHERE id = ?");
                    $istmt->bind_param('si', $webPath, $userId);
                    $istmt->execute();
                    $istmt->close();
                    $msg = 'Profile and image updated.';
                    // delete old image file if exists and not placeholder
                    if (!empty($user['image'])) {
                        $old = $_SERVER['DOCUMENT_ROOT'] . $user['image'];
                        if (file_exists($old) && strpos(realpath($old), realpath($uploadsDir)) === 0) {
                            @unlink($old);
                        }
                    }
                } else {
                    $errors[] = 'Failed to move uploaded file.';
                }
            }
        } else {
            $errors[] = 'Image upload error.';
        }
    }

    // Handle password change
    $current = $_POST['current_password'] ?? '';
    $new = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';
    if ($current !== '' || $new !== '' || $confirm !== '') {
        // require all three
        if ($current === '' || $new === '' || $confirm === '') {
            $errors[] = 'To change password, fill current, new and confirm fields.';
        } else {
            // verify current
            if (!password_verify($current, $user['password'])) {
                $errors[] = 'Current password is incorrect.';
            } elseif ($new !== $confirm) {
                $errors[] = 'New password and confirmation do not match.';
            } else {
                // update password hashed
                $hash = password_hash($new, PASSWORD_DEFAULT);
                $pstmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                $pstmt->bind_param('si', $hash, $userId);
                $pstmt->execute();
                $pstmt->close();
                $msg = 'Password changed successfully.';
            }
        }
    }

    // Refresh user data for display
    $rstmt = $conn->prepare("SELECT id, username, name, email, image, password FROM users WHERE id = ? LIMIT 1");
    $rstmt->bind_param('i', $userId);
    $rstmt->execute();
    $rres = $rstmt->get_result();
    if ($rres && $rres->num_rows) $user = $rres->fetch_assoc();
    $rstmt->close();
}

// Simple escape helper
function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }

?>
<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Profile - Staff</title>
    <style>
        body{font-family:Arial,Helvetica,sans-serif;background:#f4fbf6;color:#133; padding:18px}
        .wrap{max-width:820px;margin:14px auto;background:#fff;padding:18px;border-radius:12px;box-shadow:0 8px 30px rgba(0,0,0,0.06)}
        h2{margin:0 0 14px;color:#0b3b2e}
        label{display:block;font-weight:700;margin-top:12px;color:#245}
        input[type=text], input[type=email], input[type=password], input[type=file]{width:100%;padding:10px;border-radius:8px;border:1px solid #dfe;box-sizing:border-box}
        .row{display:flex;gap:14px}
        .col{flex:1}
        .avatar{width:140px;height:140px;border-radius:12px;background:#eef;display:flex;align-items:center;justify-content:center;overflow:hidden}
        .avatar img{width:100%;height:100%;object-fit:cover}
        .actions{margin-top:16px;display:flex;gap:10px}
        button{background:linear-gradient(135deg,#0b3b2e,#145a32);color:#fff;padding:10px 16px;border-radius:10px;border:none;font-weight:900;cursor:pointer}
        .secondary{background:#fff;border:2px solid #e6f3ea;color:#145a32}
        .msg{padding:10px;border-radius:8px;margin-bottom:10px}
        .msg.success{background:#e8f9ee;color:#0b3b2e}
        .msg.error{background:#fff0f0;color:#a12}
        small{color:#446;display:block;margin-top:6px}
        /* Success pulse animation for inputs */
        @keyframes pulseSuccess {
            0% { box-shadow: 0 0 0 0 rgba(34,197,94,0.0); }
            50% { box-shadow: 0 8px 30px 4px rgba(34,197,94,0.18); }
            100% { box-shadow: 0 0 0 0 rgba(34,197,94,0.0); }
        }
        .saved-animate { animation: pulseSuccess 900ms ease forwards; }
        .msg.success { animation: fadeInUp 320ms ease; }
        @keyframes fadeInUp { from {opacity:0; transform: translateY(6px);} to {opacity:1; transform:none;} }
    </style>
</head>
<body>
<div class="wrap">
    <h2>My Profile</h2>
    <?php if (!empty($msg)): ?><div class="msg success"><?php echo e($msg); ?></div><?php endif; ?>
    <?php if (!empty($errors)): ?><div class="msg error"><?php echo implode('<br>', array_map('e',$errors)); ?></div><?php endif; ?>

    <form method="post" enctype="multipart/form-data">
        <div class="row">
            <div class="col">
                <label>Username</label>
                <input type="text" value="<?php echo e($user['username']); ?>" disabled>

                <label>Name</label>
                <input type="text" value="<?php echo e($user['name']); ?>" disabled>

                <label>Email</label>
                <input type="email" value="<?php echo e($user['email']); ?>" disabled>

                <div style="margin-top:8px;">
                    <button type="button" id="togglePasswordBtn" style="background:#fff;border:2px solid #e6f3ea;padding:8px 12px;border-radius:8px;cursor:pointer;font-weight:800;color:#145a32;">Change Password</button>
                </div>

                <div id="passwordSection" style="display:none;margin-top:10px;">
                    <input type="password" name="current_password" placeholder="Current password">
                    <input type="password" name="new_password" placeholder="New password" style="margin-top:8px">
                    <input type="password" name="confirm_password" placeholder="Confirm new password" style="margin-top:8px">
                    <small>Leave password fields empty if you don't want to change your password.</small>
                </div>
            </div>

            <div style="width:220px;text-align:center">
                <div class="avatar" id="avatarPreview" style="width:160px;height:160px;border-radius:12px;background:#eef;display:flex;align-items:center;justify-content:center;overflow:hidden;border:4px solid #f3f8f4;box-shadow:0 8px 18px rgba(12,35,20,0.04)">
                    <img id="avatarImg" src="<?php echo e($imgUrl); ?>" alt="avatar" style="width:100%;height:100%;object-fit:cover;display:block;" onerror="this.style.display='none'">
                    <div id="noAvatar" style="display:none;padding:8px;color:#0b3b2e;font-weight:900">No Image</div>
                </div>
                <label style="margin-top:12px;display:block">Change Image</label>
                <input type="file" id="imageInput" name="image" accept="image/*">
                
            </div>
        </div>

        <div class="actions">
            <button type="submit">Save Changes</button>
            <button type="button" class="secondary" onclick="location.href='../staff_dashboard.php?view=main'">Back</button>
        </div>
    </form>
</div>
        <script>
        // Toggle password fields
        document.getElementById('togglePasswordBtn').addEventListener('click', function(){
            var sec = document.getElementById('passwordSection');
            if(!sec) return;
            if(sec.style.display === 'none' || sec.style.display === ''){
                sec.style.display = 'block';
                this.textContent = 'Cancel Password Change';
                this.style.background = 'linear-gradient(135deg,#0b3b2e,#145a32)';
                this.style.color = '#fff';
            } else {
                sec.style.display = 'none';
                this.textContent = 'Change Password';
                this.style.background = '#fff';
                this.style.color = '#145a32';
                // clear inputs
                Array.from(sec.querySelectorAll('input[type="password"]')).forEach(i=>i.value='');
            }
        });

        // Image preview
        const imgInput = document.getElementById('imageInput');
        const avatarImg = document.getElementById('avatarImg');
        const noAvatar = document.getElementById('noAvatar');
        if(imgInput){
            imgInput.addEventListener('change', function(ev){
                const f = this.files && this.files[0];
                if(!f){ return; }
                const url = URL.createObjectURL(f);
                if(avatarImg){ avatarImg.src = url; avatarImg.style.display = 'block'; }
                if(noAvatar) noAvatar.style.display = 'none';
            });
        }

        // If avatar image failed to load, show No Image text
        if(avatarImg){
            avatarImg.addEventListener('error', function(){
                this.style.display = 'none';
                if(noAvatar) noAvatar.style.display = 'block';
            });
        }
        </script>

        <?php if (!empty($msg)): ?>
        <script>
        // When the server reports success, highlight the name and email inputs briefly
        document.addEventListener('DOMContentLoaded', function(){
            try{
                var n = document.querySelector('input[name="name"]');
                var e = document.querySelector('input[name="email"]');
                if(n) { n.classList.add('saved-animate'); setTimeout(()=>n.classList.remove('saved-animate'),1100); }
                if(e) { e.classList.add('saved-animate'); setTimeout(()=>e.classList.remove('saved-animate'),1100); }
            }catch(err){ console.warn('Highlight animation failed', err); }
        });
        </script>
        <?php endif; ?>
        </script>
</body>
</html>
