<?php
// ================================================================
// ADMIN USER CREATION + DEMO ROSTER ASSERTIONS
// Run: php tests/admin_users_test.php
// Uses a throwaway SQLite file so the live database is untouched.
// ================================================================
$tmp = sys_get_temp_dir() . '/admin_users_test_' . getmypid() . '.sqlite';
@unlink($tmp);
@unlink($tmp . '-wal');
@unlink($tmp . '-shm');
putenv('DB_PATH=' . $tmp);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/enrollment_helpers.php';

$pass = 0; $fail = 0;
function check($label, $got, $want) {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  PASS  $label\n"; }
    else { $fail++; echo "  FAIL  $label = " . var_export($got, true) . " (expected " . var_export($want, true) . ")\n"; }
}
function count_rows($db, $sql) { return (int)$db->query($sql)->fetchColumn(); }

echo "== demo roster ==\n";
// Fresh DB: admin(1) + original demo teacher(1) + 54 = 56 teachers,
// and 3 original demo students + 96 = 99 students.
check('teacher rows seeded', count_rows($db, "SELECT COUNT(*) FROM teachers"), 56);
check('student rows seeded', count_rows($db, "SELECT COUNT(*) FROM students"), 99);
check('teacher001 login exists', count_rows($db, "SELECT COUNT(*) FROM users WHERE email='teacher001@school.com'"), 1);
check('teacher054 login exists', count_rows($db, "SELECT COUNT(*) FROM users WHERE email='teacher054@school.com'"), 1);
check('student001 login exists', count_rows($db, "SELECT COUNT(*) FROM users WHERE email='student001@school.com'"), 1);
check('student096 login exists', count_rows($db, "SELECT COUNT(*) FROM users WHERE email='student096@school.com'"), 1);
check('first roster employee number TCH-002', count_rows($db, "SELECT COUNT(*) FROM teachers WHERE employee_number='TCH-002'"), 1);
check('last roster employee number TCH-055', count_rows($db, "SELECT COUNT(*) FROM teachers WHERE employee_number='TCH-055'"), 1);
check('first roster student number STU-004', count_rows($db, "SELECT COUNT(*) FROM students WHERE student_number='STU-004'"), 1);
check('last roster student number STU-099', count_rows($db, "SELECT COUNT(*) FROM students WHERE student_number='STU-099'"), 1);
check('roster full names are unique (teachers)', count_rows($db, "SELECT COUNT(DISTINCT full_name) FROM teachers"), 56);
check('roster full names are unique (students)', count_rows($db, "SELECT COUNT(DISTINCT full_name) FROM students"), 99);

$hashes = $db->query("SELECT password FROM users WHERE email GLOB 'teacher[0-9]*@school.com' OR email GLOB 'student[0-9]*@school.com'")->fetchAll(PDO::FETCH_COLUMN);
$demo_ok = 0;
foreach ($hashes as $h) if (password_verify('password123', $h)) $demo_ok++;
check('all 150 roster accounts use the demo password', $demo_ok, 150);

echo "\n== idempotency ==\n";
seed_demo_roster($db);
check('second seed adds no teachers', count_rows($db, "SELECT COUNT(*) FROM teachers"), 56);
check('second seed adds no students', count_rows($db, "SELECT COUNT(*) FROM students"), 99);
check('second seed adds no logins', count_rows($db, "SELECT COUNT(*) FROM users"), 155);

echo "\n== single student creation ==\n";
$year = get_active_year_id($db);
$section = 'G11-MATH-A26'; // the seeded demo class belongs to this section
$row = [
    'student_number' => 'TEST-900',
    'full_name' => 'Test Learner',
    'email' => '',
    'section' => $section,
    'password' => '',
];
check('blank email passes validation', validate_student_row($db, $row, $year, [], []), []);
$made = create_student_account($db, $row['student_number'], $row['full_name'], $row['email'] ?: null, $row['section'], $row['password']);
check('login email derived from number', $made['email'], 'test900@school.local');
check('generated password is long enough', strlen($made['password']) >= 8, true);
check('status active under open registration', $made['status'], 'active');
$enrolled = enroll_student_in_section($db, $made['user_id'], $section, $year);
check('auto-enrolled in the section class', $enrolled, 1);
check('duplicate number rejected', in_array('student_number already exists', validate_student_row($db, $row, $year, [], [])), true);
$row['student_number'] = 'TEST-901';
$row['email'] = 'teacher001@school.com';
check('duplicate email rejected', in_array('Email already registered', validate_student_row($db, $row, $year, [], [])), true);

echo "\n== approval + notification ==\n";
$db->prepare("INSERT INTO users (role, email, password, status) VALUES ('student', ?, ?, 'pending')")
    ->execute(['pending@school.com', password_hash('pendingpass', PASSWORD_DEFAULT)]);
$uid = (int)$db->lastInsertId();
$db->prepare("UPDATE users SET status='active' WHERE id=? AND status='pending'")->execute([$uid]);
check('pending account becomes active', $db->query("SELECT status FROM users WHERE id=$uid")->fetchColumn(), 'active');
notify($db, $uid, 'Your account has been approved.', 'dashboard.php');
check('approval notification recorded', count_rows($db, "SELECT COUNT(*) FROM notifications WHERE user_id=$uid AND is_read=0"), 1);

echo "\n$pass passed, $fail failed\n";
$db = null;
@unlink($tmp);
@unlink($tmp . '-wal');
@unlink($tmp . '-shm');
exit($fail ? 1 : 0);
