<?php
// Include PHPMailer
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
require __DIR__ . '/PHPMailer-master/src/Exception.php';
require __DIR__ . '/PHPMailer-master/src/PHPMailer.php';
require __DIR__ . '/PHPMailer-master/src/SMTP.php';

// --- Database connection & AJAX handlers ---
$conn = new mysqli("localhost", "root", "", "cafemanagement");
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// uploads paths (server filesystem and web path)
$uploadsDir = dirname(__DIR__) . '/uploads/';
$uploadsWeb = '/cafe/uploads/';
// ensure staff upload folder exists
if (!is_dir($uploadsDir . 'staff')) {
    @mkdir($uploadsDir . 'staff', 0755, true);
}

// Handle AJAX POST actions (add/delete)
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['action'])) {
    header('Content-Type: application/json');
    $action = $_POST['action'];

    if ($action === "add") {
        $staff_id = $_POST['staff_id'] ?? '';
        $name = $_POST['name'] ?? '';
        $email = $_POST['email'] ?? '';
        $username = $_POST['username'] ?? '';
        $plain_password = $_POST['password'] ?? ''; // plain text from JS
        $image = $_POST['image'] ?? '';
        $role = "STAFF";

        // Validate
        if (empty($staff_id) || empty($name) || empty($email) || empty($username) || empty($plain_password)) {
            echo json_encode(['success' => false, 'error' => 'Missing required fields']);
            exit;
        }

        // Hash password before saving
        $hashed_password = password_hash($plain_password, PASSWORD_DEFAULT);

        // If client sent a data URI, save it to uploads/staff and store the web path in DB
        if (is_string($image) && strpos($image, 'data:') === 0) {
            // parse data URI
            if (preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64,(.*)$/', $image, $m)) {
                $mime = $m[1];
                $b64 = $m[2];
                $ext = 'png';
                if (strpos($mime, 'jpeg') !== false || strpos($mime, 'jpg') !== false) $ext = 'jpg';
                elseif (strpos($mime, 'gif') !== false) $ext = 'gif';

                $filename = $staff_id . '_' . time() . '.' . $ext;
                $filepath = $uploadsDir . 'staff/' . $filename;
                $webpath = $uploadsWeb . 'staff/' . $filename;

                $decoded = base64_decode($b64);
                if ($decoded !== false) {
                    // attempt to save file
                    file_put_contents($filepath, $decoded);
                    // store only the filename in DB (keep DB small and consistent)
                    // e.g. 'STF001_1630000000.jpg' — client will prepend uploads path when serving
                    $image = 'staff/' . $filename;
                } else {
                    // fallback: keep original data so it's at least returned
                    // (this may be truncated by DB column size)
                }
            }
        }

        $stmt = $conn->prepare("INSERT INTO users (staff_id, role, name, image, email, username, password) VALUES (?, ?, ?, ?, ?, ?, ?)");
        if (!$stmt) {
            echo json_encode(['success' => false, 'error' => $conn->error]);
            exit;
        }
        $stmt->bind_param("sssssss", $staff_id, $role, $name, $image, $email, $username, $hashed_password);

        if ($stmt->execute()) {
            // Send Email
            $mail = new PHPMailer(true);
            try {
                $mail->isSMTP();
                $mail->Host = 'smtp.gmail.com';
                $mail->SMTPAuth = true;
                $mail->Username = 'ryanjosephacbang69@gmail.com';
                $mail->Password = 'ubsz gdfj bmgl ufxk';
                $mail->SMTPSecure = 'tls';
                $mail->Port = 587;

                $mail->setFrom('no-reply@miamore.cafe', 'Mi Amore Cafe');
                $mail->addAddress($email, $name);
                $mail->isHTML(true);
                $mail->Subject = 'Welcome to Mi Amore Cafe!';

                $baseHost = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
                // Prepare logo path and a fallback web URL
                $logoPath = $uploadsDir . 'logo.jpg';
                $logoUrl = $baseHost . '/cafe/uploads/logo.jpg';
                $loginUrl = $baseHost . '/cafesystem/login.php';
                // If the logo file exists on disk, embed it in the email so clients display it reliably
                $logoCid = $logoUrl; // fallback to the web URL
                if (file_exists($logoPath)) {
                    try {
                        $mail->addEmbeddedImage($logoPath, 'mi_amore_logo');
                        $logoCid = 'cid:mi_amore_logo';
                    } catch (Exception $e) {
                        // keep fallback URL
                    }
                }
                $year = date('Y');

                                // Misty green theme for email header/button and friendlier colors
                                $mail->Body = <<<HTML
<div style="background:#f6f7f9;padding:20px;font-family:Arial,Helvetica,sans-serif;color:#334d40;">
  <table width="100%" cellpadding="0" cellspacing="0" role="presentation">
    <tr><td align="center">
            <table style="max-width:600px;width:100%;background:#ffffff;border-radius:8px;overflow:hidden;border:1px solid #e6e6e6;">
                <tr>
                    <td style="background:#7fbf9e;padding:12px 18px;text-align:left;color:#ffffff;font-size:20px;font-weight:700;">
                        <div style="display:flex;align-items:center;gap:12px;">
                            <div style="flex:0 0 auto;margin-right:8px;">
                                <img src="{$logoCid}" alt="Mi Amore Logo" style="height:36px;border-radius:6px;display:inline-block;object-fit:cover;" />
                            </div>
                            <div style="font-weight:700;font-size:20px;color:#ffffff;">Mi Amore Cafe</div>
                        </div>
                    </td>
                </tr>
        <tr>
          <td style="padding:24px;">
            <h2 style="color:#333;font-size:18px;margin:0 0 10px;">Welcome, {$name}!</h2>
            <p style="color:#555;font-size:14px;line-height:1.5;margin:0 0 16px;">
              Your staff account has been created. Use the credentials below to sign in.
            </p>
            <div style="background:#f3f6f1;padding:12px;border-radius:6px;margin:16px 0;color:#233;">
              <div style="margin-bottom:8px;"><strong style="display:block;color:#333;">Username</strong><span style="color:#556b2f;">{$username}</span></div>
              <div><strong style="display:block;margin-top:6px;color:#333;">Password</strong><span style="color:#556b2f;">{$plain_password}</span></div>
            </div>
                        <!-- Login button removed as requested -->
            <p style="font-size:12px;color:#999;margin:12px 0 0;">If you did not expect this email, please contact the administrator.</p>
          </td>
        </tr>
        <tr>
                        <td style="background:#fafafa;padding:12px;text-align:center;font-size:12px;color:#88998b;">
            © {$year} Mi Amore Cafe — Please do not share your password.
          </td>
        </tr>
      </table>
    </td></tr>
  </table>
</div>
HTML;

                $mail->AltBody = "Welcome to Mi Amore Cafe, {$name}!\n\n"
                    . "Username: {$username}\n"
                    . "Password: {$plain_password}\n\n"
                    . "Login: {$loginUrl}";

                $mail->send();
            } catch (Exception $e) {
                error_log("Email not sent: " . $mail->ErrorInfo);
            }

            // Return date_added
            $result = $conn->query("SELECT date_added FROM users WHERE staff_id = '" . $conn->real_escape_string($staff_id) . "'");
            $date_added = ($result && $row = $result->fetch_assoc()) ? $row['date_added'] : date("Y-m-d H:i:s");

            echo json_encode([
                'success' => true,
                'message' => 'Staff added successfully.',
                'date_added' => $date_added
            ]);
            exit;
        } else {
            echo json_encode(['success' => false, 'error' => $stmt->error]);
            exit;
        }
    }

    if ($action === "delete") {
        $email = $_POST['email'] ?? '';
        $stmt = $conn->prepare("DELETE FROM users WHERE email = ? AND role = 'STAFF'");
        if (!$stmt) {
            echo json_encode(['success' => false, 'error' => $conn->error]);
            exit;
        }
        $stmt->bind_param("s", $email);
        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'message' => 'Staff deleted successfully.']);
            exit;
        } else {
            echo json_encode(['success' => false, 'error' => $stmt->error]);
            exit;
        }
    }
}

// GET list
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'list') {
    header('Content-Type: application/json');
    $result = $conn->query("SELECT staff_id, name, email, username, password, image, date_added FROM users WHERE role = 'STAFF' ORDER BY date_added DESC");
    $rows = [];
    if ($result) {
        while ($r = $result->fetch_assoc()) {
            $img = $r['image'] ?? '';

            // Normalize image value we return to client: prefer a web-accessible path
            $image_for_client = '';
            if (is_string($img) && $img !== '') {
                // If DB already contains a data URI -> leave it (legacy)
                if (strpos($img, 'data:') === 0) {
                    $image_for_client = $img;
                }
                // If DB contains our stored folder+filename e.g. 'staff/filename.jpg' or just filename
                else if (preg_match('/^(staff\/)?[^\/]+\.(jpe?g|png|gif|webp)$/i', $img)) {
                    $name = basename($img);
                    $image_for_client = $uploadsWeb . 'staff/' . $name;
                }
                // If DB contains an absolute web path already, use as-is
                else if (strpos($img, '/') === 0 || stripos($img, 'http') === 0) {
                    $image_for_client = $img;
                }
                // If it looks like base64 without header, prefix data URI
                else if (preg_match('/^[A-Za-z0-9+\/=\s]+$/', $img) && strlen($img) > 50) {
                    $image_for_client = 'data:image/jpeg;base64,' . preg_replace('/\s+/', '', $img);
                } else {
                    // fallback: use as-is (may be empty or unknown format)
                    $image_for_client = $img;
                }
            }

            $rows[] = array_merge($r, [
                'image_length' => is_string($img) ? strlen($img) : 0,
                'image_is_data_uri' => is_string($img) && strpos($img, 'data:') === 0,
                'image_preview' => is_string($img) ? substr($img, 0, 120) : '',
                // Friendly field the client should use for <img src="...">
                'image_url' => $image_for_client
            ]);
        }
    }
    // Use PARTIAL_OUTPUT_ON_ERROR so invalid UTF-8 in binary image data doesn't break the whole response
    echo json_encode($rows, JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Management</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        /* Match menu_management color palette and scrollbars (misty green theme) */
        body { background: linear-gradient(135deg,#e8f8ec,#c7efcf); font-family: 'Poppins', sans-serif; color: #2e6b52; margin: 0; padding: 20px; }
        .content { max-width: 1200px; margin: 0 auto; }
        /* Staff grid and cards styled to match menu_management look */
        .staff-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:20px;margin-top:14px;min-height:0;}
        /* Match menu_management scrollbar styling for grid and page */
        html, body, .staff-grid {
            scrollbar-width: thin; /* Firefox */
            scrollbar-color: #95d5b2 transparent; /* Firefox */
        }

        /* WebKit-based browsers (Chrome, Edge, Safari) */
        html::-webkit-scrollbar, body::-webkit-scrollbar, .staff-grid::-webkit-scrollbar {
            width: 10px; height: 10px;
        }
        html::-webkit-scrollbar-track, body::-webkit-scrollbar-track, .staff-grid::-webkit-scrollbar-track {
            background: transparent;
        }
        html::-webkit-scrollbar-thumb, body::-webkit-scrollbar-thumb, .staff-grid::-webkit-scrollbar-thumb {
            background: #9fd4b7;
            border-radius: 8px;
            border: 2px solid transparent; /* creates padding so color looks consistent */
            background-clip: padding-box;
        }
        /* Slightly darker on hover for affordance */
        html::-webkit-scrollbar-thumb:hover, body::-webkit-scrollbar-thumb:hover, .staff-grid::-webkit-scrollbar-thumb:hover {
            background: #7fc1a9;
        }
        /* Ensure the page can show a scrollbar when content overflows */
        html, body { -ms-overflow-style: auto; }

        .staff-card{background:#ffffff;border-radius:14px;box-shadow:0 8px 18px rgba(0,0,0,0.08);padding:10px;text-align:center;transition:transform .18s ease;border:1px solid #cce3de;cursor:pointer;display:flex;flex-direction:column}
        .staff-card:hover{transform:translateY(-6px);box-shadow:0 14px 24px rgba(127,191,158,0.18)}
        .staff-card img{width:100%;height:160px;object-fit:cover;border-radius:12px;background:#f3f3f3}
        .staff-card h6{margin:10px 0 4px;color:#2d6a4f;font-weight:600}
        .staff-card p.sub{color:#2d6a4f;margin:0;font-size:13px}
        .add-card{display:flex;flex-direction:column;align-items:center;justify-content:center;border:2px dashed #7fbf9e;border-radius:12px;background:#f8fff9;padding:12px;font-weight:700;color:#2e6b52}
        .add-card:hover{background:#e6f7ec;transform:scale(1.03)}
        .small-note{font-size:12px;color:#7fbf9e;margin-top:8px}
    </style>
</head>
<body>
    <div class="content">
        <div id="staff" class="section">
            <h4 class="mb-3">Staff Management</h4>
            <div id="staffContainer" class="staff-grid"></div>
        </div>

        <!-- Add Modal -->
        <div id="addStaffModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);justify-content:center;align-items:center;z-index:1000;">
            <div style="background:#fffaf0;padding:25px;border-radius:12px;width:350px;">
                <h5 style="color:#556b2f;margin-bottom:15px;text-align:center;">Add New Staff</h5>
                <input id="staffName" type="text" placeholder="Full Name" style="width:100%;padding:8px;margin-bottom:8px;border:1px solid #ccc;border-radius:8px;">
                <input id="staffEmail" type="email" placeholder="Email Address" style="width:100%;padding:8px;margin-bottom:8px;border:1px solid #ccc;border-radius:8px;">
                <input id="staffImage" type="file" accept="image/*" style="width:100%;padding:8px;margin-bottom:8px;border:1px solid #ccc;border-radius:8px;">
                <div style="display:flex;justify-content:space-between;margin-top:10px;">
                    <button onclick="closeAddModal()" style="background:#ccc;color:#333;border:none;border-radius:8px;padding:6px 12px;">Cancel</button>
                    <button onclick="addStaff()" style="background:#6b8e23;color:white;border:none;border-radius:8px;padding:6px 12px;">Add</button>
                </div>
            </div>
        </div>

        <!-- Details Modal -->
        <div id="staffDetailsModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);justify-content:center;align-items:center;z-index:1000;">
            <div style="background:#fffaf0;padding:25px;border-radius:12px;width:360px;">
                <div style="text-align:center;">
                    <img id="detailImg" src="" style="width:100px;height:100px;object-fit:cover;border-radius:50%;margin-bottom:10px;">
                    <h5 id="detailName" style="color:#556b2f;margin-bottom:5px;"></h5>
                    <p id="detailID" style="margin:0;color:#777;"></p>
                </div>
                <hr>
                <p><strong>Username:</strong> <span id="detailUser"></span></p>
                <p><strong>Password:</strong> <span id="detailPass"></span></p>
                <p><strong>Email:</strong> <span id="detailEmail"></span></p>
                <p><strong>Date Added:</strong> <span id="detailDate"></span></p>
                <div style="display:flex;justify-content:space-between;margin-top:15px;">
                    <button onclick="closeDetails()" style="background:#ccc;color:#333;border:none;border-radius:8px;padding:6px 12px;">Close</button>
                    <button onclick="openDeleteModal()" style="background:#8b0000;color:white;border:none;border-radius:8px;padding:6px 12px;">Delete</button>
                </div>
            </div>
        </div>

        <!-- Delete Modal -->
        <div id="deleteModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);justify-content:center;align-items:center;z-index:1000;">
            <div style="background:#fffaf0;padding:25px;border-radius:12px;width:360px;">
                <h5 style="color:#8b0000;margin-bottom:10px;text-align:center;">Remove Staff</h5>
                <p style="text-align:center;">Provide a reason for removal:</p>
                <textarea id="deleteReason" placeholder="Reason..." style="width:100%;padding:8px;border:1px solid #ccc;border-radius:8px;margin-bottom:12px;height:60px;"></textarea>
                <div style="display:flex;justify-content:space-between;">
                    <button onclick="closeDeleteModal()" style="background:#ccc;color:#333;border:none;border-radius:8px;padding:6px 12px;">Cancel</button>
                    <button onclick="confirmDelete()" style="background:#8b0000;color:white;border:none;border-radius:8px;padding:6px 12px;">Confirm</button>
                </div>
            </div>
        </div>
    </div>

    <script>
        let staffList = [];
        let staffCounter = 1;
        let selectedStaffIndex = null;

        document.addEventListener('DOMContentLoaded', function() {
            const scriptName = window.location.pathname.split('/').pop();
            fetch(scriptName + '?action=list')
                .then(r => r.json())
                .then(data => {
                    staffList = data.map(s => {
                        // Normalize server-provided image field into a usable src
                        // Prefer the normalized `image_url` the server now returns
                        let imgSrc = '';
                        try {
                            const raw = s.image_url || s.image || '';
                            if (!raw) {
                                imgSrc = 'https://via.placeholder.com/200x150?text=No+Image';
                            } else if (raw.indexOf('data:') === 0) {
                                // already a data URI
                                imgSrc = raw;
                            } else if (/^[A-Za-z0-9+/=\s]+$/.test(raw.replace(/\s+/g, '')) && raw.length > 50) {
                                // looks like base64 content (no header)
                                imgSrc = 'data:image/jpeg;base64,' + raw.replace(/\s+/g, '');
                            } else if (raw.indexOf('/') === 0 || raw.indexOf('http') === 0) {
                                // a web path or absolute URL
                                imgSrc = raw;
                            } else {
                                // fallback: try using as-is
                                imgSrc = raw;
                            }
                        } catch(e) {
                            imgSrc = 'https://via.placeholder.com/200x150?text=No+Image';
                        }

                        return {
                            id: s.staff_id,
                            name: s.name,
                            email: s.email,
                            username: s.username,
                            password: s.password, // hashed in DB
                            plain_password: "Mi Amore Staff", // default plain password
                            date: s.date_added ? new Date(s.date_added).toLocaleDateString() : '',
                            img: imgSrc
                        };
                    });
                    const nums = staffList.map(s => parseInt(s.id.replace(/\D/g, ''), 10)).filter(n => !isNaN(n));
                    staffCounter = nums.length ? Math.max(...nums) + 1 : 1;
                    renderStaff();
                })
                .catch(console.error);
        });

        function closeAddModal() { document.getElementById("addStaffModal").style.display = "none"; }
        function closeDetails() { document.getElementById("staffDetailsModal").style.display = "none"; }
        function openDeleteModal() { document.getElementById("deleteModal").style.display = "flex"; }
        function closeDeleteModal() {
            document.getElementById("deleteModal").style.display = "none";
            document.getElementById("deleteReason").value = "";
        }

        function buildInitials(n) { return (n||'').split(/\s+/).filter(Boolean).map(p=>p[0].toUpperCase()).join(''); }
        function uniqueUsername(base) {
            let u = base, i=1;
            while(staffList.some(s=>s.username===u)) u = base + i++;
            return u;
        }

        function addStaff() {
            const name = document.getElementById("staffName").value.trim();
            const email = document.getElementById("staffEmail").value.trim();
            const file = document.getElementById("staffImage").files[0];
            if (!name || !email || !file) return alert("Complete all fields and upload an image.");

            const reader = new FileReader();
            reader.onload = e => {
                const staff_id = 'STF' + String(staffCounter++).padStart(3,'0');
                const username = uniqueUsername('Mi Amore Staff ' + buildInitials(name));
                const plain_password = 'Mi Amore Staff'; // will be hashed in PHP

                const form = new URLSearchParams();
                form.append('action', 'add');
                form.append('staff_id', staff_id);
                form.append('name', name);
                form.append('email', email);
                form.append('username', username);
                form.append('password', plain_password);
                form.append('image', e.target.result);

                fetch(window.location.pathname.split('/').pop(), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: form
                })
                .then(r => { if (!r.ok) throw new Error(); return r.json(); })
                .then(res => {
                    if (res.success) {
                        const newStaff = {
                            id: staff_id, name, email, username,
                            password: '',
                            plain_password: plain_password,
                            date: res.date_added ? new Date(res.date_added).toLocaleDateString() : '',
                            img: e.target.result
                        };
                        staffList.unshift(newStaff);
                        renderStaff();
                        closeAddModal();
                        document.getElementById("staffName").value = "";
                        document.getElementById("staffEmail").value = "";
                        document.getElementById("staffImage").value = "";
                    } else {
                        alert("Error: " + (res.error || "Unknown"));
                    }
                })
                .catch(() => {});
            };
            reader.readAsDataURL(file);
        }

        function renderStaff() {
            const c = document.getElementById("staffContainer");
            c.innerHTML = "";
            staffList.forEach((s, i) => {
                const d = document.createElement("div");
                d.className = 'staff-card';
                d.innerHTML = `
                    <img src="${s.img}" alt="${s.name}">
                    <h6>${s.name}</h6>
                    <p class="sub">${s.id}</p>
                    <p style="color:#777;font-size:13px;margin-top:auto">${s.username}</p>
                `;
                d.onclick = () => openDetails(i);
                c.appendChild(d);
            });

            // Add-card appended after existing staff
            const addCard = document.createElement('div');
            addCard.className = 'add-card staff-card';
            addCard.innerHTML = `<div style="font-size:28px;margin-bottom:8px;">+ </div><div>Add Staff</div><div class="small-note">Click to add new staff</div>`;
            addCard.onclick = () => { document.getElementById('addStaffModal').style.display='flex'; };
            c.appendChild(addCard);
        }

        function openDetails(i) {
            selectedStaffIndex = i;
            const s = staffList[i];

            // Generate asterisks equal to password length
            const asterisks = '*'.repeat(s.plain_password.length);

            document.getElementById("detailImg").src = s.img;
            document.getElementById("detailName").textContent = s.name;
            document.getElementById("detailID").textContent = s.id;
            document.getElementById("detailUser").textContent = s.username;
            document.getElementById("detailPass").textContent = asterisks;  // Only here
            document.getElementById("detailEmail").textContent = s.email;
            document.getElementById("detailDate").textContent = s.date;
            document.getElementById("staffDetailsModal").style.display = "flex";
        }

        function confirmDelete() {
            const reason = document.getElementById("deleteReason").value.trim();
            if (!reason) return alert("Provide a reason.");
            if (selectedStaffIndex === null) return;
            const s = staffList[selectedStaffIndex];
            if (!confirm(`Remove ${s.name}?`)) return;

            const form = new URLSearchParams();
            form.append('action', 'delete');
            form.append('email', s.email);

            fetch(window.location.pathname.split('/').pop(), {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: form
            })
            .then(r => r.json())
            .then(res => {
                if (res.success) {
                    staffList.splice(selectedStaffIndex, 1);
                    renderStaff();
                    selectedStaffIndex = null;
                    closeDeleteModal();
                    closeDetails();
                    alert("Staff removed.");
                } else {
                    alert("Error: " + res.error);
                }
            })
            .catch(() => console.log("Delete failed"));
        }
    </script>
</body>
</html>