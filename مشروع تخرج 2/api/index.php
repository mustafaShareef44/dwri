<?php
declare(strict_types=1);

use Dawri\Auth;
use Dawri\BookingService;
use Dawri\Config;
use Dawri\Database;
use Dawri\Http;
use Dawri\HttpException;

$root = dirname(__DIR__);
require_once $root . '/src/HttpException.php';
require_once $root . '/src/Config.php';
require_once $root . '/src/Http.php';
require_once $root . '/src/Database.php';
require_once $root . '/src/Auth.php';
require_once $root . '/src/BookingService.php';
Config::load($root);
Auth::startSession();
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');

function localDateRange(?string $date): array
{
    $zone = new DateTimeZone(Config::get('APP_TIMEZONE', 'Asia/Hebron'));
    $value = $date ?: (new DateTimeImmutable('now', $zone))->format('Y-m-d');
    $startLocal = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
    if (!$startLocal || $startLocal->format('Y-m-d') !== $value) {
        throw new HttpException(422, 'التاريخ غير صالح.');
    }
    $endLocal = $startLocal->modify('+1 day');
    $utc = new DateTimeZone('UTC');
    return [
        $startLocal->setTimezone($utc)->format('Y-m-d H:i:s'),
        $endLocal->setTimezone($utc)->format('Y-m-d H:i:s'),
        $value,
    ];
}

function localDateTimeToUtc(string $value): string
{
    $zone = new DateTimeZone(Config::get('APP_TIMEZONE', 'Asia/Hebron'));
    $local = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $zone);
    if (!$local || $local->format('Y-m-d\TH:i') !== $value) {
        throw new HttpException(422, 'وقت الفترة غير صالح.');
    }
    return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function utcToLocal(?string $value): ?string
{
    if (!$value) {
        return null;
    }
    return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone(Config::get('APP_TIMEZONE', 'Asia/Hebron')))
        ->format('Y-m-d\TH:i');
}

function serviceAccess(PDO $db, array $user, int $serviceId): void
{
    if ($user['role'] === 'admin') {
        return;
    }
    $query = $db->prepare('SELECT 1 FROM staff_services WHERE user_id = :user AND service_id = :service');
    $query->execute(['user' => $user['id'], 'service' => $serviceId]);
    if (!$query->fetchColumn()) {
        throw new HttpException(403, 'هذه الخدمة غير مسندة إلى حساب الموظف.');
    }
}

function createAudit(PDO $db, int $actor, string $action, string $entity, ?int $entityId): void
{
    BookingService::audit($db, $actor, $action, $entity, $entityId);
}

$route = trim((string)($_GET['route'] ?? ''), '/');
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$input = in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true) ? Http::input() : [];

try {
    if ($method === 'OPTIONS') {
        Http::respond(['ok' => true], 204);
    }

    if ($route === 'csrf' && $method === 'GET') {
        Http::ok(['token' => Auth::csrfToken(), 'user' => Auth::currentUser()]);
    }

    if ($route === 'auth/me' && $method === 'GET') {
        Http::ok(['user' => Auth::currentUser()]);
    }

    if ($route === 'auth/setup-status' && $method === 'GET') {
        $db = Database::connection();
        $query = $db->query("SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id WHERE r.code = 'admin'");
        Http::ok(['available' => (int)$query->fetchColumn() === 0]);
    }

    if ($route === 'public/queue' && $method === 'GET') {
        $db = Database::connection();
        $currentQuery = $db->query(
            "SELECT b.public_code, s.name AS service_name, b.status
             FROM bookings b
             JOIN service_slots sl ON sl.id = b.service_slot_id
             JOIN services s ON s.id = sl.service_id
             WHERE b.current_marker = 1
             LIMIT 1"
        );
        $current = $currentQuery->fetch() ?: null;
        [$start, $end, $localDate] = localDateRange(isset($_GET['date']) ? (string)$_GET['date'] : null);
        $waitingQuery = $db->prepare(
            "SELECT b.public_code, s.name AS service_name, sl.starts_at_utc
             FROM bookings b
             JOIN service_slots sl ON sl.id = b.service_slot_id
             JOIN services s ON s.id = sl.service_id
             WHERE b.status = 'arrived' AND sl.starts_at_utc >= :start_at AND sl.starts_at_utc < :end_at
             ORDER BY b.arrived_at_utc ASC, b.id ASC
             LIMIT 12"
        );
        $waitingQuery->execute(['start_at' => $start, 'end_at' => $end]);
        $waiting = $waitingQuery->fetchAll();
        foreach ($waiting as &$item) {
            $item['starts_at'] = utcToLocal($item['starts_at_utc']);
            unset($item['starts_at_utc']);
        }
        unset($item);
        Http::ok(['current' => $current, 'waiting' => $waiting, 'date' => $localDate]);
    }

    if ($route === 'auth/register' && $method === 'POST') {
        Auth::verifyCsrf();
        $db = Database::connection();
        $username = Http::requireText($input, 'username', 50, 3);
        if (!preg_match('/^[A-Za-z0-9_.-]+$/', $username)) {
            throw new HttpException(422, 'اسم المستخدم يقبل الحروف اللاتينية والأرقام والنقطة والشرطة فقط.');
        }
        $displayName = Http::requireText($input, 'display_name', 100, 2);
        $password = (string)($input['password'] ?? '');
        if (strlen($password) < 10 || strlen($password) > 200) {
            throw new HttpException(422, 'يجب أن تتكون كلمة المرور من 10 أحرف على الأقل.');
        }
        $roleId = Auth::roleId($db, 'reviewer');
        $query = $db->prepare(
            'INSERT INTO users (role_id, username, display_name, password_hash)
             VALUES (:role, :username, :display_name, :password_hash)'
        );
        try {
            $query->execute([
                'role' => $roleId,
                'username' => $username,
                'display_name' => $displayName,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw new HttpException(409, 'اسم المستخدم مستخدم بالفعل.');
            }
            throw $exception;
        }
        $userId = (int)$db->lastInsertId();
        Auth::login([
            'id' => $userId,
            'username' => $username,
            'display_name' => $displayName,
            'role_code' => 'reviewer',
            'role_label' => 'مراجع',
        ]);
        createAudit($db, $userId, 'account.registered', 'user', $userId);
        Http::ok(['user' => Auth::currentUser()], 201);
    }

    if ($route === 'auth/setup-admin' && $method === 'POST') {
        Auth::verifyCsrf();
        $setupToken = (string)($input['setup_token'] ?? '');
        $expectedToken = Config::get('SETUP_TOKEN', '');
        if ($expectedToken === '' || !hash_equals($expectedToken, $setupToken)) {
            throw new HttpException(403, 'رمز التهيئة غير صحيح أو انتهت صلاحيته.');
        }
        $username = Http::requireText($input, 'username', 50, 3);
        if (!preg_match('/^[A-Za-z0-9_.-]+$/', $username)) {
            throw new HttpException(422, 'اسم المستخدم يقبل الحروف اللاتينية والأرقام والنقطة والشرطة فقط.');
        }
        $displayName = Http::requireText($input, 'display_name', 100, 2);
        $password = (string)($input['password'] ?? '');
        if (strlen($password) < 12 || strlen($password) > 200) {
            throw new HttpException(422, 'كلمة مرور المدير يجب أن تكون 12 حرفاً على الأقل.');
        }
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $roleQuery = $db->prepare("SELECT id FROM roles WHERE code = 'admin' FOR UPDATE");
            $roleQuery->execute();
            $roleId = (int)$roleQuery->fetchColumn();
            if ($roleId < 1) {
                throw new HttpException(500, 'الأدوار الأساسية غير مهيأة.');
            }
            $count = $db->prepare('SELECT COUNT(*) FROM users WHERE role_id = :role');
            $count->execute(['role' => $roleId]);
            if ((int)$count->fetchColumn() > 0) {
                throw new HttpException(409, 'تم إنشاء المدير الأول مسبقاً.');
            }
            $insert = $db->prepare('INSERT INTO users (role_id, username, display_name, password_hash) VALUES (:role, :username, :name, :hash)');
            $insert->execute(['role' => $roleId, 'username' => $username, 'name' => $displayName, 'hash' => password_hash($password, PASSWORD_DEFAULT)]);
            $userId = (int)$db->lastInsertId();
            createAudit($db, $userId, 'admin.initialized', 'user', $userId);
            $db->commit();

            $envPath = $root . '/.env';
            $envLines = file($envPath, FILE_IGNORE_NEW_LINES) ?: [];
            $envLines = array_values(array_filter($envLines, static fn(string $line): bool => !str_starts_with(trim($line), 'SETUP_TOKEN=')));
            file_put_contents($envPath, implode(PHP_EOL, $envLines) . PHP_EOL, LOCK_EX);
            @unlink($root . '/storage/setup-token.txt');
            Auth::login([
                'id' => $userId,
                'username' => $username,
                'display_name' => $displayName,
                'role_code' => 'admin',
                'role_label' => 'مدير',
            ]);
            Http::ok(['user' => Auth::currentUser()], 201);
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($exception instanceof HttpException) {
                throw $exception;
            }
            if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                throw new HttpException(409, 'اسم المستخدم مستخدم بالفعل.');
            }
            throw $exception;
        }
    }

    if ($route === 'auth/login' && $method === 'POST') {
        Auth::verifyCsrf();
        $db = Database::connection();
        $username = Http::requireText($input, 'username', 50, 1);
        $password = (string)($input['password'] ?? '');
        $query = $db->prepare(
            'SELECT u.id, u.username, u.display_name, u.password_hash, r.code AS role_code, r.label_ar AS role_label
             FROM users u JOIN roles r ON r.id = u.role_id
             WHERE u.username = :username AND u.is_active = 1 LIMIT 1'
        );
        $query->execute(['username' => $username]);
        $user = $query->fetch();
        if (!$user || !password_verify($password, $user['password_hash'])) {
            throw new HttpException(401, 'اسم المستخدم أو كلمة المرور غير صحيحة.');
        }
        Auth::login($user);
        createAudit($db, (int)$user['id'], 'account.login', 'user', (int)$user['id']);
        Http::ok(['user' => Auth::currentUser()]);
    }

    if ($route === 'auth/logout' && $method === 'POST') {
        Auth::verifyCsrf();
        $user = Auth::currentUser();
        if ($user) {
            createAudit(Database::connection(), (int)$user['id'], 'account.logout', 'user', (int)$user['id']);
        }
        Auth::logout();
        Http::ok(['logged_out' => true]);
    }

    if ($route === 'services' && $method === 'GET') {
        $db = Database::connection();
        $query = $db->query('SELECT id, name, description, estimated_duration_minutes FROM services WHERE is_active = 1 ORDER BY name');
        Http::ok($query->fetchAll());
    }

    if ($route === 'slots' && $method === 'GET') {
        $serviceId = Http::requireInt($_GET, 'service_id');
        $db = Database::connection();
        $query = $db->prepare(
            "SELECT sl.id, sl.service_id, sl.starts_at_utc, sl.ends_at_utc, sl.capacity,
                    (SELECT COUNT(*) FROM bookings b
                     WHERE b.service_slot_id = sl.id AND b.status IN ('booked','arrived','called','in_service')) AS booked_count
             FROM service_slots sl JOIN services s ON s.id = sl.service_id
             WHERE sl.service_id = :service AND sl.is_open = 1 AND s.is_active = 1
               AND sl.starts_at_utc > UTC_TIMESTAMP()
             ORDER BY sl.starts_at_utc LIMIT 100"
        );
        $query->execute(['service' => $serviceId]);
        $slots = $query->fetchAll();
        foreach ($slots as &$slot) {
            $slot['starts_at'] = utcToLocal($slot['starts_at_utc']);
            $slot['ends_at'] = utcToLocal($slot['ends_at_utc']);
            $slot['remaining'] = max(0, (int)$slot['capacity'] - (int)$slot['booked_count']);
            unset($slot['starts_at_utc'], $slot['ends_at_utc']);
        }
        unset($slot);
        Http::ok($slots);
    }

    if ($route === 'bookings' && $method === 'GET') {
        $user = Auth::requireRole('reviewer');
        $db = Database::connection();
        $query = $db->prepare(
            'SELECT b.id, b.public_code, b.status, b.created_at_utc,
                    s.name AS service_name, sl.starts_at_utc, sl.ends_at_utc
             FROM bookings b
             JOIN service_slots sl ON sl.id = b.service_slot_id
             JOIN services s ON s.id = sl.service_id
             WHERE b.user_id = :user
             ORDER BY b.created_at_utc DESC LIMIT 100'
        );
        $query->execute(['user' => $user['id']]);
        $rows = $query->fetchAll();
        foreach ($rows as &$row) {
            $row['starts_at'] = utcToLocal($row['starts_at_utc']);
            $row['ends_at'] = utcToLocal($row['ends_at_utc']);
            unset($row['starts_at_utc'], $row['ends_at_utc']);
        }
        unset($row);
        Http::ok($rows);
    }

    if ($route === 'bookings' && $method === 'POST') {
        Auth::verifyCsrf();
        $user = Auth::requireRole('reviewer');
        $slotId = Http::requireInt($input, 'service_slot_id');
        $key = (string)($input['request_key'] ?? '');
        if (!preg_match('/^[a-f0-9-]{36}$/i', $key)) {
            throw new HttpException(422, 'مفتاح الطلب غير صالح.');
        }
        Http::ok(BookingService::create(Database::connection(), (int)$user['id'], $slotId, strtolower($key)), 201);
    }

    if ($route === 'bookings/cancel' && $method === 'POST') {
        Auth::verifyCsrf();
        $user = Auth::requireRole('reviewer');
        Http::ok(BookingService::cancel(Database::connection(), (int)$user['id'], Http::requireInt($input, 'booking_id')));
    }

    if ($route === 'staff/services' && $method === 'GET') {
        $user = Auth::requireRole('staff', 'admin');
        $db = Database::connection();
        if ($user['role'] === 'admin') {
            $query = $db->query('SELECT id, name FROM services WHERE is_active = 1 ORDER BY name');
        } else {
            $query = $db->prepare('SELECT s.id, s.name FROM services s JOIN staff_services ss ON ss.service_id = s.id WHERE ss.user_id = :user AND s.is_active = 1 ORDER BY s.name');
            $query->execute(['user' => $user['id']]);
        }
        Http::ok($query->fetchAll());
    }

    if ($route === 'staff/queue' && $method === 'GET') {
        $user = Auth::requireRole('staff', 'admin');
        $db = Database::connection();
        [$start, $end] = localDateRange(isset($_GET['date']) ? (string)$_GET['date'] : null);
        $serviceId = isset($_GET['service_id']) && $_GET['service_id'] !== 'all' ? (int)$_GET['service_id'] : null;
        if ($serviceId) {
            serviceAccess($db, $user, $serviceId);
        }
        $sql = 'SELECT b.id, b.public_code, b.status, b.arrived_at_utc,
                       s.id AS service_id, s.name AS service_name, sl.id AS service_slot_id,
                       sl.starts_at_utc, sl.ends_at_utc
                FROM bookings b
                JOIN service_slots sl ON sl.id = b.service_slot_id
                JOIN services s ON s.id = sl.service_id';
        $params = ['start_at' => $start, 'end_at' => $end];
        if ($user['role'] === 'staff') {
            $sql .= ' JOIN staff_services ss ON ss.service_id = s.id AND ss.user_id = :staff_id';
            $params['staff_id'] = $user['id'];
        }
        $sql .= ' WHERE sl.starts_at_utc >= :start_at AND sl.starts_at_utc < :end_at';
        if ($serviceId) {
            $sql .= ' AND s.id = :service_id';
            $params['service_id'] = $serviceId;
        }
        $sql .= " ORDER BY CASE WHEN b.status = 'arrived' THEN 0 WHEN b.status = 'booked' THEN 1 ELSE 2 END,
                  b.arrived_at_utc, sl.starts_at_utc, b.id LIMIT 500";
        $query = $db->prepare($sql);
        $query->execute($params);
        $rows = $query->fetchAll();
        foreach ($rows as &$row) {
            $row['starts_at'] = utcToLocal($row['starts_at_utc']);
            unset($row['starts_at_utc'], $row['ends_at_utc'], $row['arrived_at_utc']);
        }
        unset($row);
        Http::ok($rows);
    }

    if ($route === 'staff/queue/next' && $method === 'POST') {
        Auth::verifyCsrf();
        $user = Auth::requireRole('staff', 'admin');
        $db = Database::connection();
        [$start, $end] = localDateRange(isset($input['date']) ? (string)$input['date'] : null);
        $serviceId = isset($input['service_id']) && $input['service_id'] !== 'all' ? (int)$input['service_id'] : null;
        if ($serviceId) {
            serviceAccess($db, $user, $serviceId);
        }
        $db->beginTransaction();
        try {
            $current = $db->query('SELECT id FROM bookings WHERE current_marker = 1 FOR UPDATE')->fetchColumn();
            if ($current !== false) {
                throw new HttpException(409, 'أنه الدور الجاري قبل استدعاء دور آخر.');
            }
            $sql = "SELECT b.id, b.user_id, b.status, s.id AS service_id
                    FROM bookings b
                    JOIN service_slots sl ON sl.id = b.service_slot_id
                    JOIN services s ON s.id = sl.service_id";
            $params = ['start_at' => $start, 'end_at' => $end];
            if ($user['role'] === 'staff') {
                $sql .= ' JOIN staff_services ss ON ss.service_id = s.id AND ss.user_id = :staff_id';
                $params['staff_id'] = $user['id'];
            }
            $sql .= " WHERE b.status = 'arrived' AND sl.starts_at_utc >= :start_at AND sl.starts_at_utc < :end_at";
            if ($serviceId) {
                $sql .= ' AND s.id = :service_id';
                $params['service_id'] = $serviceId;
            }
            $sql .= ' ORDER BY b.arrived_at_utc, b.id LIMIT 1 FOR UPDATE';
            $nextQuery = $db->prepare($sql);
            $nextQuery->execute($params);
            $next = $nextQuery->fetch();
            if (!$next) {
                throw new HttpException(404, 'لا يوجد مراجع حاضر في التصفية الحالية.');
            }
            $update = $db->prepare("UPDATE bookings SET status = 'called', called_at_utc = UTC_TIMESTAMP() WHERE id = :id AND status = 'arrived'");
            $update->execute(['id' => $next['id']]);
            BookingService::event($db, (int)$next['id'], (int)$user['id'], 'arrived', 'called', 'staff_called');
            createAudit($db, (int)$user['id'], 'queue.called', 'booking', (int)$next['id']);
            $db->commit();
            Http::ok(['booking_id' => (int)$next['id'], 'status' => 'called']);
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($exception instanceof HttpException) {
                throw $exception;
            }
            if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                throw new HttpException(409, 'يوجد دور قيد الخدمة بالفعل. أنهه أولاً.');
            }
            throw $exception;
        }
    }

    if ($route === 'staff/bookings/status' && $method === 'POST') {
        Auth::verifyCsrf();
        $user = Auth::requireRole('staff', 'admin');
        $db = Database::connection();
        $bookingId = Http::requireInt($input, 'booking_id');
        $action = (string)($input['action'] ?? '');
        $transitions = [
            'arrive' => ['booked', 'arrived', 'arrived_at_utc'],
            'no_show' => ['booked', 'no_show', null],
            'restore_arrival' => ['no_show', 'arrived', 'arrived_at_utc'],
            'start' => ['called', 'in_service', 'started_at_utc'],
            'complete' => ['in_service', 'completed', 'completed_at_utc'],
        ];
        if (!isset($transitions[$action])) {
            throw new HttpException(422, 'الإجراء غير صالح.');
        }
        [$from, $to, $timeColumn] = $transitions[$action];
        $db->beginTransaction();
        try {
            $query = $db->prepare(
                'SELECT b.id, b.user_id, b.service_slot_id, b.status, s.id AS service_id, sl.capacity
                 FROM bookings b
                 JOIN service_slots sl ON sl.id = b.service_slot_id
                 JOIN services s ON s.id = sl.service_id
                 WHERE b.id = :id FOR UPDATE'
            );
            $query->execute(['id' => $bookingId]);
            $booking = $query->fetch();
            if (!$booking) {
                throw new HttpException(404, 'الحجز غير موجود.');
            }
            serviceAccess($db, $user, (int)$booking['service_id']);
            if ($booking['status'] !== $from) {
                throw new HttpException(409, 'حالة الحجز تغيرت. حدّث القائمة قبل المحاولة.');
            }
            if ($action === 'restore_arrival') {
                $duplicate = $db->prepare(
                    "SELECT COUNT(*) FROM bookings
                     WHERE user_id = :user AND service_slot_id = :slot AND id <> :booking
                       AND status IN ('booked','arrived','called','in_service')"
                );
                $duplicate->execute(['user' => $booking['user_id'], 'slot' => $booking['service_slot_id'], 'booking' => $bookingId]);
                if ((int)$duplicate->fetchColumn() > 0) {
                    throw new HttpException(409, 'لدى المراجع حجز نشط آخر لهذه الفترة. عالج الحجز الآخر قبل إعادته إلى الطابور.');
                }
                $occupiedQuery = $db->prepare(
                    "SELECT COUNT(*) FROM bookings
                     WHERE service_slot_id = :slot AND status IN ('booked','arrived','called','in_service')"
                );
                $occupiedQuery->execute(['slot' => $booking['service_slot_id']]);
                if ((int)$occupiedQuery->fetchColumn() >= (int)$booking['capacity']) {
                    throw new HttpException(409, 'اكتملت سعة الفترة بعد تسجيل عدم الحضور؛ لا يمكن إعادته إلى الانتظار الآن.');
                }
            }
            $timeUpdate = $timeColumn ? ", {$timeColumn} = UTC_TIMESTAMP()" : '';
            $update = $db->prepare("UPDATE bookings SET status = :status{$timeUpdate} WHERE id = :id");
            $update->execute(['status' => $to, 'id' => $bookingId]);
            BookingService::event($db, $bookingId, (int)$user['id'], $from, $to, 'staff_' . $action);
            createAudit($db, (int)$user['id'], 'booking.' . $action, 'booking', $bookingId);
            $db->commit();
            Http::ok(['booking_id' => $bookingId, 'status' => $to]);
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($exception instanceof HttpException) {
                throw $exception;
            }
            if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                throw new HttpException(409, 'هناك دور آخر قيد الخدمة. أنهه قبل متابعة دور جديد.');
            }
            throw $exception;
        }
    }

    if ($route === 'admin/services' && $method === 'GET') {
        Auth::requireRole('admin');
        $db = Database::connection();
        Http::ok($db->query(
            'SELECT s.id, s.name, s.description, s.estimated_duration_minutes, s.is_active,
                    (SELECT COUNT(*) FROM service_slots sl WHERE sl.service_id = s.id) AS slot_count,
                    (SELECT COUNT(*) FROM bookings b JOIN service_slots sl ON sl.id = b.service_slot_id WHERE sl.service_id = s.id) AS booking_count
             FROM services s ORDER BY s.id DESC'
        )->fetchAll());
    }

    if ($route === 'admin/services' && $method === 'POST') {
        Auth::verifyCsrf();
        $user = Auth::requireRole('admin');
        $db = Database::connection();
        if (($input['action'] ?? '') === 'delete') {
            $serviceId = Http::requireInt($input, 'service_id');
            $db->beginTransaction();
            try {
                $serviceQuery = $db->prepare('SELECT id, name FROM services WHERE id = :id FOR UPDATE');
                $serviceQuery->execute(['id' => $serviceId]);
                $service = $serviceQuery->fetch();
                if (!$service) {
                    throw new HttpException(404, 'الخدمة غير موجودة أو سبق حذفها.');
                }

                $slotQuery = $db->prepare('SELECT id FROM service_slots WHERE service_id = :service FOR UPDATE');
                $slotQuery->execute(['service' => $serviceId]);
                $slotIds = array_map('intval', $slotQuery->fetchAll(PDO::FETCH_COLUMN));
                $bookingIds = [];
                if ($slotIds) {
                    $slotMarks = implode(',', array_fill(0, count($slotIds), '?'));
                    $bookingQuery = $db->prepare("SELECT id FROM bookings WHERE service_slot_id IN ({$slotMarks}) FOR UPDATE");
                    $bookingQuery->execute($slotIds);
                    $bookingIds = array_map('intval', $bookingQuery->fetchAll(PDO::FETCH_COLUMN));
                    if ($bookingIds) {
                        $bookingMarks = implode(',', array_fill(0, count($bookingIds), '?'));
                        $events = $db->prepare("DELETE FROM booking_events WHERE booking_id IN ({$bookingMarks})");
                        $events->execute($bookingIds);
                        $bookingAudit = $db->prepare("DELETE FROM audit_logs WHERE entity_type = 'booking' AND entity_id IN ({$bookingMarks})");
                        $bookingAudit->execute($bookingIds);
                        $bookings = $db->prepare("DELETE FROM bookings WHERE id IN ({$bookingMarks})");
                        $bookings->execute($bookingIds);
                    }
                    $slotAudit = $db->prepare("DELETE FROM audit_logs WHERE entity_type = 'service_slot' AND entity_id IN ({$slotMarks})");
                    $slotAudit->execute($slotIds);
                    $slots = $db->prepare("DELETE FROM service_slots WHERE id IN ({$slotMarks})");
                    $slots->execute($slotIds);
                }

                $assignments = $db->prepare('DELETE FROM staff_services WHERE service_id = :service');
                $assignments->execute(['service' => $serviceId]);
                $serviceAudit = $db->prepare("DELETE FROM audit_logs WHERE entity_type = 'service' AND entity_id = :service");
                $serviceAudit->execute(['service' => $serviceId]);
                $delete = $db->prepare('DELETE FROM services WHERE id = :service');
                $delete->execute(['service' => $serviceId]);
                $db->commit();
                Http::ok(['id' => $serviceId, 'deleted_slots' => count($slotIds), 'deleted_bookings' => count($bookingIds)]);
            } catch (Throwable $exception) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                if ($exception instanceof HttpException) {
                    throw $exception;
                }
                throw $exception;
            }
        }
        if (($input['action'] ?? '') === 'set_active') {
            $serviceId = Http::requireInt($input, 'service_id');
            $isActive = filter_var($input['is_active'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isActive === null) {
                throw new HttpException(422, 'حالة الخدمة غير صالحة.');
            }
            $serviceQuery = $db->prepare('SELECT id, is_active FROM services WHERE id = :id FOR UPDATE');
            $serviceQuery->execute(['id' => $serviceId]);
            if (!$serviceQuery->fetch()) {
                throw new HttpException(404, 'الخدمة غير موجودة.');
            }
            if (!$isActive) {
                $activeBookings = $db->prepare(
                    "SELECT COUNT(*) FROM bookings b JOIN service_slots sl ON sl.id = b.service_slot_id
                     WHERE sl.service_id = :service AND b.status IN ('booked','arrived','called','in_service')"
                );
                $activeBookings->execute(['service' => $serviceId]);
                if ((int)$activeBookings->fetchColumn() > 0) {
                    throw new HttpException(409, 'لا يمكن إيقاف الخدمة لوجود حجوزات نشطة. عالج الحجوزات أولاً.');
                }
            }
            $update = $db->prepare('UPDATE services SET is_active = :active WHERE id = :id');
            $update->execute(['active' => (int)$isActive, 'id' => $serviceId]);
            createAudit($db, (int)$user['id'], $isActive ? 'service.activated' : 'service.deactivated', 'service', $serviceId);
            Http::ok(['id' => $serviceId, 'is_active' => (int)$isActive]);
        }
        $name = Http::requireText($input, 'name', 100, 2);
        $description = trim((string)($input['description'] ?? ''));
        $duration = isset($input['estimated_duration_minutes']) && $input['estimated_duration_minutes'] !== ''
            ? filter_var($input['estimated_duration_minutes'], FILTER_VALIDATE_INT)
            : null;
        if ($duration !== null && ($duration === false || $duration < 1 || $duration > 600)) {
            throw new HttpException(422, 'مدة الخدمة يجب أن تكون بين 1 و600 دقيقة.');
        }
        $query = $db->prepare('INSERT INTO services (name, description, estimated_duration_minutes) VALUES (:name, :description, :duration)');
        $query->execute(['name' => $name, 'description' => $description ?: null, 'duration' => $duration]);
        $id = (int)$db->lastInsertId();
        createAudit($db, (int)$user['id'], 'service.created', 'service', $id);
        Http::ok(['id' => $id], 201);
    }

    if ($route === 'admin/slots' && $method === 'GET') {
        Auth::requireRole('admin');
        $db = Database::connection();
        [$start, $end] = localDateRange(isset($_GET['date']) ? (string)$_GET['date'] : null);
        $query = $db->prepare(
            'SELECT sl.id, sl.service_id, s.name AS service_name, sl.starts_at_utc, sl.ends_at_utc,
                    sl.capacity, sl.is_open,
                    (SELECT COUNT(*) FROM bookings b WHERE b.service_slot_id = sl.id
                     AND b.status IN (\'booked\',\'arrived\',\'called\',\'in_service\')) AS booked_count
             FROM service_slots sl JOIN services s ON s.id = sl.service_id
             WHERE sl.starts_at_utc >= :start_at AND sl.starts_at_utc < :end_at
             ORDER BY sl.starts_at_utc, s.name'
        );
        $query->execute(['start_at' => $start, 'end_at' => $end]);
        $rows = $query->fetchAll();
        foreach ($rows as &$row) {
            $row['starts_at'] = utcToLocal($row['starts_at_utc']);
            $row['ends_at'] = utcToLocal($row['ends_at_utc']);
            unset($row['starts_at_utc'], $row['ends_at_utc']);
        }
        unset($row);
        Http::ok($rows);
    }

    if ($route === 'admin/slots' && $method === 'POST') {
        Auth::verifyCsrf();
        $user = Auth::requireRole('admin');
        $db = Database::connection();
        $action = (string)($input['action'] ?? 'create');
        if ($action === 'create') {
            $serviceId = Http::requireInt($input, 'service_id');
            $start = localDateTimeToUtc(Http::requireText($input, 'starts_at', 16, 16));
            $end = localDateTimeToUtc(Http::requireText($input, 'ends_at', 16, 16));
            $capacity = Http::requireInt($input, 'capacity');
            if ($capacity > 500 || $end <= $start) {
                throw new HttpException(422, 'تحقق من وقت نهاية الفترة والسعة (1 إلى 500).');
            }
            $query = $db->prepare(
                'INSERT INTO service_slots (service_id, starts_at_utc, ends_at_utc, capacity, is_open)
                 VALUES (:service, :starts, :ends, :capacity, 1)'
            );
            try {
                $query->execute(['service' => $serviceId, 'starts' => $start, 'ends' => $end, 'capacity' => $capacity]);
            } catch (PDOException $exception) {
                if ($exception->getCode() === '23000') {
                    throw new HttpException(409, 'توجد فترة تبدأ في هذا الوقت لهذه الخدمة.');
                }
                throw $exception;
            }
            $id = (int)$db->lastInsertId();
            createAudit($db, (int)$user['id'], 'slot.created', 'service_slot', $id);
            Http::ok(['id' => $id], 201);
        }
        if ($action === 'update') {
            $slotId = Http::requireInt($input, 'slot_id');
            $capacity = Http::requireInt($input, 'capacity');
            $isOpen = filter_var($input['is_open'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($capacity > 500 || $isOpen === null) {
                throw new HttpException(422, 'تحقق من السعة وحالة فتح الفترة.');
            }
            $db->beginTransaction();
            try {
                $slotQuery = $db->prepare('SELECT id, capacity FROM service_slots WHERE id = :id FOR UPDATE');
                $slotQuery->execute(['id' => $slotId]);
                if (!$slotQuery->fetch()) {
                    throw new HttpException(404, 'الفترة غير موجودة.');
                }
                $count = $db->prepare("SELECT COUNT(*) FROM bookings WHERE service_slot_id = :slot AND status IN ('booked','arrived','called','in_service')");
                $count->execute(['slot' => $slotId]);
                $occupied = (int)$count->fetchColumn();
                if ($capacity < $occupied || (!$isOpen && $occupied > 0)) {
                    throw new HttpException(409, 'لا يمكن خفض السعة عن الحجوزات النشطة أو إغلاق فترة مشغولة.');
                }
                $update = $db->prepare('UPDATE service_slots SET capacity = :capacity, is_open = :is_open WHERE id = :id');
                $update->execute(['capacity' => $capacity, 'is_open' => (int)$isOpen, 'id' => $slotId]);
                createAudit($db, (int)$user['id'], 'slot.updated', 'service_slot', $slotId);
                $db->commit();
                Http::ok(['id' => $slotId]);
            } catch (Throwable $exception) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $exception;
            }
        }
        throw new HttpException(422, 'إجراء الفترة غير معروف.');
    }

    if ($route === 'admin/staff' && $method === 'GET') {
        Auth::requireRole('admin');
        $db = Database::connection();
        $query = $db->query(
            "SELECT u.id, u.username, u.display_name, u.is_active,
                    GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR '، ') AS services,
                    GROUP_CONCAT(DISTINCT ss.service_id ORDER BY ss.service_id SEPARATOR ',') AS service_ids
             FROM users u JOIN roles r ON r.id = u.role_id
             LEFT JOIN staff_services ss ON ss.user_id = u.id
             LEFT JOIN services s ON s.id = ss.service_id
             WHERE r.code = 'staff'
             GROUP BY u.id ORDER BY u.display_name"
        );
        Http::ok($query->fetchAll());
    }

    if ($route === 'admin/staff' && $method === 'POST') {
        Auth::verifyCsrf();
        $admin = Auth::requireRole('admin');
        $db = Database::connection();
        if (($input['action'] ?? '') === 'assign_services') {
            $staffId = Http::requireInt($input, 'staff_id');
            if (!isset($input['service_ids']) || !is_array($input['service_ids'])) {
                throw new HttpException(422, 'حدد قائمة الخدمات المراد إسنادها.');
            }
            $serviceIds = array_values(array_unique(array_map('intval', $input['service_ids'])));
            if (in_array(0, $serviceIds, true) || in_array(-1, $serviceIds, true)) {
                throw new HttpException(422, 'قائمة الخدمات غير صالحة.');
            }
            $db->beginTransaction();
            try {
                $staffQuery = $db->prepare("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = :id AND r.code = 'staff' AND u.is_active = 1 FOR UPDATE");
                $staffQuery->execute(['id' => $staffId]);
                if (!$staffQuery->fetchColumn()) {
                    throw new HttpException(404, 'حساب الموظف غير موجود أو غير فعال.');
                }
                if ($serviceIds) {
                    $marks = implode(',', array_fill(0, count($serviceIds), '?'));
                    $check = $db->prepare("SELECT COUNT(*) FROM services WHERE is_active = 1 AND id IN ({$marks})");
                    $check->execute($serviceIds);
                    if ((int)$check->fetchColumn() !== count($serviceIds)) {
                        throw new HttpException(422, 'يمكن إسناد الخدمات النشطة فقط.');
                    }
                }
                $remove = $db->prepare('DELETE FROM staff_services WHERE user_id = :user');
                $remove->execute(['user' => $staffId]);
                if ($serviceIds) {
                    $assign = $db->prepare('INSERT INTO staff_services (user_id, service_id) VALUES (:user, :service)');
                    foreach ($serviceIds as $serviceId) {
                        $assign->execute(['user' => $staffId, 'service' => $serviceId]);
                    }
                }
                createAudit($db, (int)$admin['id'], 'staff.services_updated', 'user', $staffId);
                $db->commit();
                Http::ok(['staff_id' => $staffId, 'assigned_services' => count($serviceIds)]);
            } catch (Throwable $exception) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                if ($exception instanceof HttpException) {
                    throw $exception;
                }
                throw $exception;
            }
        }
        $username = Http::requireText($input, 'username', 50, 3);
        if (!preg_match('/^[A-Za-z0-9_.-]+$/', $username)) {
            throw new HttpException(422, 'اسم المستخدم يقبل الحروف اللاتينية والأرقام والنقطة والشرطة فقط.');
        }
        $displayName = Http::requireText($input, 'display_name', 100, 2);
        $password = (string)($input['password'] ?? '');
        if (strlen($password) < 10 || strlen($password) > 200) {
            throw new HttpException(422, 'كلمة المرور المؤقتة يجب أن تكون 10 أحرف على الأقل.');
        }
        $serviceIds = array_values(array_unique(array_map('intval', (array)($input['service_ids'] ?? []))));
        $roleId = Auth::roleId($db, 'staff');
        $db->beginTransaction();
        try {
            $insert = $db->prepare('INSERT INTO users (role_id, username, display_name, password_hash) VALUES (:role, :username, :name, :hash)');
            $insert->execute(['role' => $roleId, 'username' => $username, 'name' => $displayName, 'hash' => password_hash($password, PASSWORD_DEFAULT)]);
            $staffId = (int)$db->lastInsertId();
            $assign = $db->prepare('INSERT INTO staff_services (user_id, service_id) VALUES (:user, :service)');
            foreach ($serviceIds as $serviceId) {
                if ($serviceId < 1) {
                    throw new HttpException(422, 'قائمة الخدمات غير صالحة.');
                }
                $assign->execute(['user' => $staffId, 'service' => $serviceId]);
            }
            createAudit($db, (int)$admin['id'], 'staff.created', 'user', $staffId);
            $db->commit();
            Http::ok(['id' => $staffId], 201);
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                throw new HttpException(409, 'اسم المستخدم مستخدم أو إحدى الخدمات غير موجودة.');
            }
            throw $exception;
        }
    }

    if ($route === 'admin/reports' && $method === 'GET') {
        Auth::requireRole('admin');
        $db = Database::connection();
        [$start, $end, $date] = localDateRange(isset($_GET['date']) ? (string)$_GET['date'] : null);
        $query = $db->prepare(
            'SELECT s.id AS service_id, s.name AS service_name, b.status, COUNT(*) AS total
             FROM bookings b
             JOIN service_slots sl ON sl.id = b.service_slot_id
             JOIN services s ON s.id = sl.service_id
             WHERE sl.starts_at_utc >= :start_at AND sl.starts_at_utc < :end_at
             GROUP BY s.id, s.name, b.status ORDER BY s.name, b.status'
        );
        $query->execute(['start_at' => $start, 'end_at' => $end]);
        Http::ok(['date' => $date, 'rows' => $query->fetchAll()]);
    }

    throw new HttpException(404, 'المسار المطلوب غير موجود.');
} catch (HttpException $exception) {
    Http::fail($exception->getMessage(), $exception->status);
} catch (Throwable $exception) {
    error_log('Dawri API error: ' . $exception::class . ': ' . $exception->getMessage());
    Http::fail('حدث خطأ داخلي. حاول مرة أخرى، وراجع سجل الخادم عند استمرار المشكلة.', 500);
}
