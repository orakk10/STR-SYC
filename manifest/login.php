<?php
// Handle secure HTTPS session cookie scope across reverse proxies (ngrok / Cloudflare / InfinityFree)
if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') {
    $_SERVER['HTTPS'] = 'on';
}

ini_set('session.cookie_httponly', 1);
ini_set('session.use_only_cookies', 1);
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    ini_set('session.cookie_secure', 1);
}

session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';

// Helper function to get role dashboard URL
function getDashboardUrl($role) {
    switch (strtolower($role)) {
        case 'super_admin':
        case 'super admin':
            return "../modules/super admin/super_admin_dashboard.php";
        case 'admin':
            return "../modules/admin/admin_dashboard.php";
        case 'faculty':
        case 'adviser':
            return "../modules/faculty/faculty_dashboard.php";
        case 'student':
            return "../modules/student/student_dashboard.php";
        case 'alumni':
            return "../modules/alumni/alumni_dashboard.php";
        default:
            return "../index.php";
    }
}

// 1. Redirect if already fully authenticated
if (isset($_SESSION['user_id']) && isset($_SESSION['role'])) {
    header("Location: " . getDashboardUrl($_SESSION['role']));
    exit();
}

// 1b. Redirect if user is in mid-2FA challenge state
if (!isset($_SESSION['user_id']) && isset($_SESSION['pending_user_id'])) {
    header("Location: ../modules/auth/2fa-challenge.php");
    exit();
}

$error = '';
if (($_GET['reason'] ?? '') === 'account_archived') {
    $error = "Your account has been archived by an administrator. Contact an administrator for assistance.";
} elseif (isset($_GET['timeout']) && $_GET['timeout'] == '1') {
    $error = "Your session has expired or you were logged in from another device. Please log in again.";
}

// 2. Handle Asynchronous (AJAX) or Native POST Submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $isAjax = (
        !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
        strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'
    ) || (
        !empty($_SERVER['HTTP_ACCEPT']) &&
        stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false
    );
    
    $identifier = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!empty($identifier) && !empty($password)) {
        $db = getDBConnection();
        
        // Fetch primary user record including security preference
        $stmt = $db->prepare("
            SELECT id, username, password, role, full_name, section_id, security_preference, require_reset
            FROM users 
            WHERE (username = :username OR lrn = :lrn)
              AND role <> 'archived'
            LIMIT 1
        ");
        $stmt->execute([
            'username' => $identifier,
            'lrn' => $identifier
        ]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user && password_verify($password, $user['password'])) {
            session_regenerate_id(true);
            $new_session_id = session_id();

            unset($_SESSION['temporary_password_prefill']);
            $role = strtolower($user['role'] ?? '');
            if (!empty($user['require_reset']) && in_array($role, ['student', 'faculty', 'adviser'], true)) {
                $_SESSION['temporary_password_prefill'] = $password;
            }

            // Check if secondary security is required
            $sec_pref = $user['security_preference'] ?? 'none';

            if ($sec_pref !== 'none' && !empty($sec_pref)) {
                // Set pending state for 2FA verification
                $_SESSION['pending_user_id'] = $user['id'];
                $_SESSION['pending_role'] = $user['role'];
                $_SESSION['pending_security_pref'] = $sec_pref;

                $challengeUrl = "../modules/auth/2fa-challenge.php";

                if ($isAjax) {
                    header('Content-Type: application/json');
                    echo json_encode(['status' => 'success', 'redirect' => $challengeUrl]);
                    exit();
                }

                header("Location: " . $challengeUrl);
                exit();
            }

            // No secondary security enabled — perform full login
            $_SESSION['user_id']    = $user['id'];
            $_SESSION['username']   = $user['username'];
            $_SESSION['full_name']  = $user['full_name'];
            $_SESSION['role']       = $user['role'];
            $_SESSION['section_id'] = $user['section_id'];

            // Single Device Login: Store current active session ID in database
            $sessionStmt = $db->prepare("UPDATE users SET current_session_id = :session_id WHERE id = :id");
            $sessionStmt->execute([
                'session_id' => $new_session_id,
                'id'         => $user['id']
            ]);

            // Clear any lingering pending flags
            unset($_SESSION['pending_user_id']);
            unset($_SESSION['pending_role']);
            unset($_SESSION['pending_security_pref']);

            // Log user activity
            try {
                $logStmt = $db->prepare("INSERT INTO activity_logs (user_id, action, ip_address) VALUES (:uid, 'User Login', :ip)");
                $logStmt->execute([
                    'uid' => $user['id'],
                    'ip'  => $_SERVER['REMOTE_ADDR']
                ]);
            } catch (Exception $e) {
                // Silently ignore if activity_logs is optional
            }

            $redirectUrl = getDashboardUrl($user['role']);
            if (!empty($_SESSION['temporary_password_prefill']) && $role === 'student') {
                $redirectUrl = "../modules/student/student_profile.php";
            } elseif (!empty($_SESSION['temporary_password_prefill']) && in_array($role, ['faculty', 'adviser'], true)) {
                $redirectUrl = "../modules/faculty/change_password.php";
            }

            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['status' => 'success', 'redirect' => $redirectUrl]);
                exit();
            }

            header("Location: " . $redirectUrl);
            exit();
        } else {
            $error = "Invalid username or password.";
        }
    } else {
        $error = "Please fill in all fields.";
    }

    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => $error]);
        exit();
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | STRAND-SYNC</title>
    <link rel="stylesheet" href="../assets/css/login.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;800&display=swap" rel="stylesheet">
    <style>
        body {
            background: linear-gradient(rgba(15, 23, 42, 0.75), rgba(15, 23, 42, 0.75)),
                url('../assets/img/school_image.jpg') no-repeat center center fixed;
            background-size: cover;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .login-container {
            width: 100%;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
        }

        .login-logo {
            width: 100%;
            max-width: 120px;
            height: auto;
            margin-bottom: 15px;
            display: inline-block;
        }

        .password-wrapper {
            position: relative;
            display: flex;
            align-items: center;
        }

        .password-wrapper input {
            width: 100%;
            padding-right: 42px;
        }

        #togglePassword.toggle-btn {
            position: absolute;
            right: 10px;
            background: transparent;
            border: none;
            color: #64748b;
            cursor: pointer;
            padding: 4px;
            font-size: 0;
            line-height: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 6px;
            transition: color 0.2s, background-color 0.2s;
        }

        #togglePassword.toggle-btn:hover,
        #togglePassword.toggle-btn:focus-visible {
            color: #2563eb;
            background-color: rgba(37, 99, 235, 0.08);
            outline: none;
        }

        #togglePassword svg {
            width: 20px;
            height: 20px;
            display: block;
        }

        #togglePassword svg.hidden {
            display: none;
        }

        .alert-box {
            padding: 10px 14px;
            border-radius: 6px;
            font-size: 0.85rem;
            margin-bottom: 15px;
            text-align: center;
        }

        .alert-danger {
            background-color: #fef2f2;
            color: #dc2626;
            border: 1px solid #fecaca;
        }

        .alert-success {
            background-color: #f0fdf4;
            color: #16a34a;
            border: 1px solid #bbf7d0;
        }

        .modal-content .alert-box {
            margin-top: 12px;
        }

        .modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.6);
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 1000;
        }

        .modal-content {
            background: white;
            padding: 25px;
            border-radius: 12px;
            width: 90%;
            max-width: 400px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.2);
        }

        .hidden {
            display: none;
        }

        .forgot-link {
            display: block;
            text-align: center;
            margin-top: 15px;
            color: #64748b;
            font-size: 0.85rem;
            text-decoration: none;
            transition: color 0.2s;
        }

        .forgot-link:hover {
            color: #2563eb;
        }
    </style>
</head>

<body>
    <div class="login-container">
        <div class="login-box">
            <div class="login-header">
                <a href="../index.php"><img src="../assets/img/logo_strandsync.png" alt="STRAND-SYNC Logo" class="login-logo"></a>
                <h1>STRAND-SYNC</h1>
                <p>Academic Management System</p>
            </div>

            <!-- Dynamic Alert Message Box -->
            <div id="alertBox" class="alert-box alert-danger <?php echo empty($error) ? 'hidden' : ''; ?>">
                <?php echo htmlspecialchars($error ?? ''); ?>
            </div>

            <!-- Login Form -->
            <form id="loginForm" method="POST" action="">
                <div class="input-group">
                    <label for="username">Username / LRN</label>
                    <input type="text" id="username" name="username" placeholder="Enter your username" required>
                </div>

                <div class="input-group">
                    <label for="password">Password</label>
                    <div class="password-wrapper">
                        <input type="password" id="password" name="password" placeholder="Enter your password" required>
                        <button type="button" id="togglePassword" class="toggle-btn" aria-label="Show password" aria-pressed="false" title="Show password"><svg id="eyeIcon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg><svg id="eyeOffIcon" class="hidden" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.94 10.94 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"></path><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg></button>
                    </div>
                </div>

                <button type="submit" id="submitBtn" class="login-btn">Secure Login</button>
            </form>

            <a href="#" id="forgotPasswordLink" class="forgot-link">Forgot Password?</a>

            <div class="login-footer">
                <p>&copy; 2026 Strand-Sync Infrastructure</p>
            </div>
        </div>
    </div>

    <!-- Account Recovery Modal -->
    <div id="resetModal" class="modal-overlay hidden">
        <div class="modal-content">
            <h3>Account Recovery</h3>
            <p style="font-size: 0.9rem; color: #475569; margin-bottom: 15px;">Enter your username. The admin will be notified to reset your password.</p>
            <div class="input-group">
                <input type="text" id="resetUsername" placeholder="Enter Username / LRN" style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 6px;">
            </div>
            <div id="resetAlert" class="alert-box alert-danger hidden" role="status" aria-live="polite"></div>
            <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px;">
                <button type="button" id="closeResetBtn" style="background: none; border: none; cursor: pointer; color: #64748b;">Cancel</button>
                <button type="button" id="submitResetBtn" style="background: #2563eb; color: white; border: none; padding: 10px 20px; border-radius: 6px; cursor: pointer;">Notify Admin</button>
            </div>
        </div>
    </div>

    <script src="../assets/js/app.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/app.js'); ?>"></script>
    <script>
        (function () {
            const toggleBtn = document.getElementById('togglePassword');
            const passwordInput = document.getElementById('password');
            const eyeIcon = document.getElementById('eyeIcon');
            const eyeOffIcon = document.getElementById('eyeOffIcon');

            if (!toggleBtn || !passwordInput) return;

            function syncIconState() {
                const isVisible = passwordInput.type === 'text';
                toggleBtn.setAttribute('aria-pressed', String(isVisible));
                const nextLabel = isVisible ? 'Hide password' : 'Show password';
                toggleBtn.setAttribute('aria-label', nextLabel);
                toggleBtn.setAttribute('title', nextLabel);

                // If external code replaced innerHTML with text, restore the two SVG icons
                if (!toggleBtn.querySelector('#eyeIcon') || !toggleBtn.querySelector('#eyeOffIcon')) {
                    toggleBtn.innerHTML =
                        '<svg id="eyeIcon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>' +
                        '<svg id="eyeOffIcon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.94 10.94 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"></path><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>';
                }

                const currentEye = toggleBtn.querySelector('#eyeIcon');
                const currentEyeOff = toggleBtn.querySelector('#eyeOffIcon');
                if (currentEye && currentEyeOff) {
                    currentEye.classList.toggle('hidden', isVisible);
                    currentEyeOff.classList.toggle('hidden', !isVisible);
                }
            }

            syncIconState();

            if (toggleBtn.dataset.passwordToggleBound !== 'true') {
                toggleBtn.dataset.passwordToggleBound = 'true';
                toggleBtn.addEventListener('click', function () {
                    passwordInput.type = passwordInput.type === 'password' ? 'text' : 'password';
                    requestAnimationFrame(syncIconState);
                });
            }
        })();
    </script>
</body>

</html>