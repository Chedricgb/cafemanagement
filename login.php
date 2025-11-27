<?php 
// Prevent caching so browser Back won't serve a stale login page
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

include 'db_connect.php';

// Check if there's an active session and redirect to appropriate dashboard
// But allow new logins for different roles (OWNER and STAFF can be logged in simultaneously)
if (!headers_sent()) {
    // Check if user is trying to access login while already having a session
    // Only redirect if the same role session exists, allow different roles to login
    $hasOwnerSession = false;
    $hasStaffSession = false;
    
    // Check OWNER session
    if (isset($_COOKIE['OWNER_SESS'])) {
        session_name('OWNER_SESS');
        @session_start();
        if (!empty($_SESSION['username']) && $_SESSION['Role'] === 'OWNER') {
            $hasOwnerSession = true;
        }
        @session_write_close();
    }
    
    // Check STAFF session
    if (isset($_COOKIE['STAFF_SESS'])) {
        session_name('STAFF_SESS');
        @session_start();
        if (!empty($_SESSION['username']) && $_SESSION['Role'] === 'STAFF') {
            $hasStaffSession = true;
        }
        @session_write_close();
    }
    
    // Only redirect if both roles are already logged in, or if accessing login page without intent to login as different role
    // For now, we'll allow the login page to be shown so users can choose which role to login as
}

$error = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // Read POST keys safely to avoid undefined index notices
    $username = isset($_POST['username']) ? trim($_POST['username']) : '';
    $password = isset($_POST['password']) ? trim($_POST['password']) : '';

    // Basic presence check — this avoids running the DB query with empty inputs
    if ($username === '' || $password === '') {
        $error = "Please enter username and password.";
    } else {
        $stmt = $conn->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result && $result->num_rows === 1) {
            $user = $result->fetch_assoc();

            if (password_verify($password, $user['password'])) {
                $role = strtoupper($user['role']);

                // Check if this role is already logged in
                $alreadyLoggedIn = false;
                if ($role === 'OWNER' && isset($_COOKIE['OWNER_SESS'])) {
                    session_name('OWNER_SESS');
                    @session_start();
                    if (!empty($_SESSION['username']) && $_SESSION['Role'] === 'OWNER') {
                        $alreadyLoggedIn = true;
                    }
                    @session_write_close();
                } elseif ($role === 'STAFF' && isset($_COOKIE['STAFF_SESS'])) {
                    session_name('STAFF_SESS');
                    @session_start();
                    if (!empty($_SESSION['username']) && $_SESSION['Role'] === 'STAFF') {
                        $alreadyLoggedIn = true;
                    }
                    @session_write_close();
                }

                // Start appropriate role-specific session (allow simultaneous OWNER and STAFF)
                if ($role === 'OWNER') {
                    session_name('OWNER_SESS');
                } elseif ($role === 'STAFF') {
                    session_name('STAFF_SESS');
                } else {
                    $error = "Invalid user role: $role";
                    $stmt->close();
                }
                
                if ($role === 'OWNER' || $role === 'STAFF') {
                    session_start();

                    $_SESSION['id'] = $user['id'];
                    $_SESSION['username'] = $user['username'];
                    $_SESSION['Role'] = $role;

                    if ($role === 'OWNER') {
                        $target = 'owner_dashboard.php';
                        if (!headers_sent()) {
                            header('Location: ' . $target);
                            exit();
                        }
                        echo '<!doctype html><html><head><meta http-equiv="refresh" content="0;url=' . htmlspecialchars($target, ENT_QUOTES) . '">';
                        echo '<script>try{window.location.replace("' . htmlspecialchars($target, ENT_QUOTES) . '");}catch(e){window.location.href="' . htmlspecialchars($target, ENT_QUOTES) . '";}</script>';
                        echo '</head><body>If you are not redirected, <a href="' . htmlspecialchars($target, ENT_QUOTES) . '">click here</a>.</body></html>';
                        exit();
                    } elseif ($role === 'STAFF') {
                        $target = 'staff_dashboard.php';
                        if (!headers_sent()) {
                            header('Location: ' . $target);
                            exit();
                        }
                        echo '<!doctype html><html><head><meta http-equiv="refresh" content="0;url=' . htmlspecialchars($target, ENT_QUOTES) . '">';
                        echo '<script>try{window.location.replace("' . htmlspecialchars($target, ENT_QUOTES) . '");}catch(e){window.location.href="' . htmlspecialchars($target, ENT_QUOTES) . '";}</script>';
                        echo '</head><body>If you are not redirected, <a href="' . htmlspecialchars($target, ENT_QUOTES) . '">click here</a>.</body></html>';
                        exit();
                    } else {
                        $error = "Invalid user role. Contact admin.";
                    }
                }
            } else {
                $error = "Invalid password.";
            }
        } else {
            $error = "User not found.";
        }

        $stmt->close();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Mi Amore | Login</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;600&display=swap" rel="stylesheet">
</link>
<style>
/* Consolidated login styles (video background + translucent card) */
*{box-sizing:border-box}
html,body{height:100%;margin:0;font-family:'Poppins',system-ui,-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif}
body{display:flex;align-items:center;justify-content:center;min-height:100vh;background:#111;color:#fff;position:relative;overflow:hidden}
body::before{content:'';position:absolute;inset:0;background:linear-gradient(rgba(6,6,6,0.12),rgba(6,6,6,0.18));pointer-events:none;z-index:0}

/* Video and overlay */
.bg-video{position:absolute;top:0;left:0;width:100%;height:100%;object-fit:cover;z-index:0}
.video-overlay{position:absolute;inset:0;background:rgba(11,28,18,0.28);z-index:1;pointer-events:none}

.login-container{width:100vw;max-width:100vw;padding:12px;position:relative;z-index:2;display:flex;justify-content:center;align-items:center;height:100vh}

/* video wrapper inside the container */
.video-wrap{position:absolute;inset:0;border-radius:inherit;overflow:hidden;z-index:0}
@media (max-width:700px){.video-wrap{height:300px}}
.login-card{background:rgba(38,32,30,0.74);border-radius:24px;padding:40px 48px;box-shadow:0 60px 140px rgba(0,0,0,0.6);border:1px solid rgba(255,255,255,0.04);position:relative;overflow:hidden;backdrop-filter:blur(6px) saturate(120%);animation:cardEntrance .6s cubic-bezier(.4,0,.2,1);width:calc(100vw - 24px);height:calc(100vh - 24px);max-width:none;margin:0;z-index:1}
@keyframes cardEntrance{from{opacity:0;transform:translateY(20px) scale(.98)}to{opacity:1;transform:translateY(0) scale(1)}}

.logo-container{text-align:left;margin-bottom:8px}
#page-title{margin:6px 0 22px 0;font-size:56px;font-weight:900;color:#c69b6a;text-transform:uppercase;letter-spacing:2px;opacity:.98;padding-left:32px}

/* logo in upper-left of the card */
.card-logo{position:absolute;top:50px;left:100px;width:120px;height:120px;z-index:4;border-radius:50%;box-shadow:0 6px 20px rgba(0,0,0,0.45);background:rgba(255,255,255,0.02);object-fit:cover;padding:0;pointer-events:none}
@media (max-width:900px){.card-logo{width:100px;height:96px;top:22px;left:48px}}
@media (max-width:480px){.card-logo{width:72px;height:72px;top:16px;left:28px}}

.glass-view{position:absolute;inset:0;border-radius:inherit;background:linear-gradient(180deg,rgba(255,255,255,0.02),rgba(255,255,255,0.01));border:1px solid rgba(255,255,255,0.05);backdrop-filter:blur(8px) saturate(120%);box-shadow:inset 0 6px 18px rgba(0,0,0,0.35);z-index:1;pointer-events:none}

/* top-left text placed beside the top-left logo without moving it */
.top-left-text{position:absolute;top:92px;left:240px;color:#c69b6a;font-weight:800;font-size:28px;letter-spacing:2px;text-shadow:0 3px 8px rgba(0,0,0,0.55);z-index:6;pointer-events:none}
@media (max-width:900px){.top-left-text{top:72px;left:200px;font-size:22px}}
@media (max-width:480px){.top-left-text{top:56px;left:150px;font-size:16px}}
.card-content{position:relative;z-index:2;display:flex;flex-direction:column;align-items:center;justify-content:center;height:100%;gap:18px;padding:36px}
.login-body{padding:4px 6px 8px 6px}
.form-group{margin-bottom:8px;position:relative;text-align:center}
label{display:block;margin-bottom:8px;font-size:18px;font-weight:700;color:rgba(255,255,255,0.95);letter-spacing:.2px}

.login-body input[type="text"],.login-body input[type="password"]{
    display:block;
    width:60%;
    max-width:760px;
    min-width:320px;
    margin:6px auto 14px auto;
    padding:1em;
    font-size:18px;
    border-radius:15px;
    border:none;
    outline:none;
    background-color:#ccc;
    box-shadow:inset 2px 5px 10px rgba(6, 103, 8, 0.3);
    transition: transform 300ms ease-in-out, box-shadow 300ms ease-in-out, background-color 300ms ease-in-out;
    color:#2b6b50;
    text-align:center;
}
.login-body input::placeholder{color:#777}
.login-body input:focus{
    background-color:#fff;
    transform:scale(1.05);
    box-shadow:13px 13px 100px #76b29a, -13px -13px 100px #7fababff;
}

.sign-in-button{display:block;margin:18px auto 8px auto;width:130px;height:40px;border-radius:999px;background:linear-gradient(180deg,#2e8b57,#1f7a45);color:#fff;font-weight:700;border:3px solid rgba(255,255,255,0.08);box-shadow:0 6px 12px rgba(0,0,0,0.45);cursor:pointer;letter-spacing:1px}
.sign-in-button:hover{transform:translateY(-2px)}

/* hide extras */
.divider,.social-buttons,.signup-link{display:none}

/* loading overlay */
.loading-overlay{position:fixed;inset:0;display:flex;align-items:center;justify-content:center;background:linear-gradient(0deg,rgba(11,28,18,0.55),rgba(11,28,18,0.6));z-index:2100;opacity:0;pointer-events:none;transition:opacity .18s ease}
.loading-overlay.show{opacity:1;pointer-events:auto}
.loader-box{background:linear-gradient(145deg,#ffffff,#eef8ef);padding:18px;border-radius:12px;display:flex;flex-direction:column;align-items:center;gap:10px;box-shadow:0 10px 30px rgba(0,0,0,0.28)}
.loader-dot{width:10px;height:10px;background:#000;border-radius:50%;margin:0 4px;animation:dot 1s infinite ease-in-out}
.loader-dots{display:flex}
.loader-dot:nth-child(2){animation-delay:.12s}
.loader-dot:nth-child(3){animation-delay:.24s}
@keyframes dot{0%,80%,100%{transform:scale(.6);opacity:.6}40%{transform:scale(1.2);opacity:1}}
</style>
</head>
<body>

<!-- page background overlay only (video moved inside the card) -->
<div class="page-bg-overlay" aria-hidden="true"></div>

    <form id="loginForm" method="POST" autocomplete="off">
        <div class="glass-container">
            <div class="login-card">
                <!-- Logo + label placed lower-right of the card -->
                <div class="card-logo-wrap" aria-hidden="true">
                    <img src="uploads/logo.jpg" alt="Mi Amore logo" class="card-logo" />
                </div>
                <!-- Additional top-left label placed beside the logo without moving the logo -->
                <div class="top-left-text" style="font-size:55px; position: absolute; top: 65px; left: 240px; font-family:Monaco, sans-serif;">MI AMORE</div>
                <div class="video-wrap">
                    <video id="bgVideo" class="bg-video" autoplay muted loop playsinline preload="auto" aria-hidden="true">
                        <source src="uploads/login_vid/ai-artwork-video_bdaf57d9-2b53-47d7-b782-ce25f4b1f72f.mp4" type="video/mp4">
                        Your browser does not support the video tag.
                    </video>
                    <div class="video-overlay" aria-hidden="true"></div>
                </div>
                <!-- Glass viewing overlay sits above the video but under the content -->
                <div class="glass-view" aria-hidden="true"></div>
                <div class="card-content">
                    <div class="glass-container">

                    </div>
                    <div class="login-body">
                    <div class="form-group">
                        <label for="username">Username</label>
                        <input id="username" name="username" type="text" required autocomplete="username" />
                    </div>
                    <div class="form-group">
                        <label for="password">Password</label>
                        <input id="password" name="password" type="password" required autocomplete="current-password" />
                    </div>
                    <button id="loginBtn" class="sign-in-button" type="submit">LOGIN</button>
                </div>
            </div>
        </div>
    </form>
        

  <?php if (!empty($error)): ?>
    <div style="text-align:center;margin-top:12px;color:#b33636;font-weight:700;"><?= htmlspecialchars($error); ?></div>
  <?php endif; ?>

  <!-- Loading overlay (added for interactivity) -->
  <div id="loadingOverlay" class="loading-overlay" aria-hidden="true">
      <div class="loader-box" role="status" aria-live="polite">
          <div style="font-weight:700;color:#2b6b50;">Logging you in…</div>
          <div class="loader-dots">
              <div class="loader-dot"></div>
              <div class="loader-dot"></div>
              <div class="loader-dot"></div>
          </div>
      </div>
  </div>

  <script>
  // Button ripple and overlay show on submit — client-side only
  (function(){
      const form = document.getElementById('loginForm');
      const btn = document.getElementById('loginBtn');
      const overlay = document.getElementById('loadingOverlay');
      if(!form || !btn || !overlay) return;

      // ripple effect on click
      btn.addEventListener('click', function(e){
          const rect = btn.getBoundingClientRect();
          const ripple = document.createElement('span');
          ripple.className = 'ripple';
          const size = Math.max(rect.width, rect.height);
          ripple.style.width = ripple.style.height = size + 'px';
          ripple.style.left = (e.clientX - rect.left - size/2) + 'px';
          ripple.style.top = (e.clientY - rect.top - size/2) + 'px';
          btn.appendChild(ripple);
          setTimeout(()=>{ ripple.remove(); }, 700);
      });

      // show overlay on submit — don't disable inputs (they wouldn't be submitted)
      // disable only the submit button and set inputs to readonly for UX (readonly fields still submit)
      form.addEventListener('submit', function(){
          overlay.classList.add('show');
          try {
              btn.disabled = true;
              Array.from(form.querySelectorAll('input')).forEach(el => {
                  if (el.type !== 'submit' && el.type !== 'button' && el.type !== 'hidden') el.readOnly = true;
              });
          } catch (e) {
              // fallback: do nothing
              console.error('UI lock failed', e);
          }
      });

      // ensure overlay removed when page restored from bfcache or when re-rendered with error
      window.addEventListener('pageshow', function(){
          overlay.classList.remove('show');
          try {
              btn.disabled = false;
              Array.from(document.querySelectorAll('form input')).forEach(i=>{ if (i.readOnly !== undefined) i.readOnly = false; });
              Array.from(document.querySelectorAll('form button')).forEach(b=>{ b.disabled = false; });
          } catch (e) {
              console.error('UI restore failed', e);
          }
      });
  })();
  </script>
  <script>
  // Prevent showing login when user is already authenticated (handles bfcache/back button)
  (function(){
      function getCookie(name){
          const match = document.cookie.match(new RegExp('(^|;)\\s*'+name+'\\s*=\\s*([^;]+)'));
          return match ? match.pop() : null;
      }

      function redirectIfSession(){
          try{
              if(getCookie('OWNER_SESS')){
                  // use replace so history does not keep login
                  window.location.replace('owner_dashboard.php');
                  return true;
              }
              if(getCookie('STAFF_SESS')){
                  window.location.replace('staff_dashboard.php');
                  return true;
              }
          }catch(e){ /* ignore */ }
          return false;
      }

      // Some browsers (Safari, Firefox) keep pages in bfcache; when page is shown from bfcache,
      // redirect if session cookies exist to avoid showing a stale login page.
      window.addEventListener('pageshow', function(evt){
          // event.persisted true indicates bfcache in many browsers
          if(evt.persisted) redirectIfSession();
      }, {passive:true});

      // Also handle popstate/back navigation
      window.addEventListener('popstate', function(){
          redirectIfSession();
      });
  })();
  </script>

</body>
</html>