<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/src/HttpException.php';
require_once $root . '/src/Config.php';
require_once $root . '/src/Database.php';
require_once $root . '/src/BookingService.php';
\Dawri\Config::load($root);

if (\Dawri\Config::get('DB_NAME') !== 'dawri') {
    fwrite(STDERR, "رفض التشغيل: أداة الاختبار مخصصة لقاعدة التطوير dawri فقط.\n");
    exit(2);
}

if (($argv[1] ?? '') === '--worker') {
    [, , $workerRoot, $userId, $slotId, $barrier, $requestKey, $resultFile] = $argv;
    $deadline = microtime(true) + 15;
    while (!is_file($barrier) && microtime(true) < $deadline) {
        usleep(10_000);
    }
    if (!is_file($barrier)) {
        file_put_contents($resultFile, 'BARRIER_TIMEOUT', LOCK_EX);
        exit(3);
    }
    try {
        $booking = \Dawri\BookingService::create(
            \Dawri\Database::connection(),
            (int)$userId,
            (int)$slotId,
            (string)$requestKey
        );
        file_put_contents($resultFile, 'CREATED:' . $booking['id'], LOCK_EX);
    } catch (\Dawri\HttpException $exception) {
        file_put_contents($resultFile, 'HTTP:' . $exception->status, LOCK_EX);
    } catch (Throwable $exception) {
        file_put_contents($resultFile, 'ERROR:' . $exception::class, LOCK_EX);
        exit(4);
    }
    exit(0);
}

$db = \Dawri\Database::connection();
$prefix = 'qa_concurrency_' . bin2hex(random_bytes(6));
$tempFiles = [];
$processes = [];
$userIds = [];
$serviceId = 0;
$slotId = 0;
$succeeded = false;

try {
    $roleQuery = $db->prepare("SELECT id FROM roles WHERE code = 'reviewer'");
    $roleQuery->execute();
    $reviewerRoleId = (int)$roleQuery->fetchColumn();
    if ($reviewerRoleId < 1) {
        throw new RuntimeException('دور المراجع غير مهيأ.');
    }

    $db->beginTransaction();
    $userInsert = $db->prepare(
        'INSERT INTO users (role_id, username, display_name, password_hash) VALUES (:role, :username, :name, :hash)'
    );
    for ($index = 1; $index <= 2; $index++) {
        $userInsert->execute([
            'role' => $reviewerRoleId,
            'username' => $prefix . '_' . $index,
            'name' => 'Temporary concurrency reviewer',
            'hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
        ]);
        $userIds[] = (int)$db->lastInsertId();
    }

    $serviceInsert = $db->prepare('INSERT INTO services (name, description) VALUES (:name, :description)');
    $serviceInsert->execute([
        'name' => $prefix,
        'description' => 'Temporary automated concurrency test',
    ]);
    $serviceId = (int)$db->lastInsertId();

    $timezone = new DateTimeZone(\Dawri\Config::get('APP_TIMEZONE', 'Asia/Hebron'));
    $utc = new DateTimeZone('UTC');
    $startsAt = (new DateTimeImmutable('tomorrow 09:00', $timezone))->setTimezone($utc)->format('Y-m-d H:i:s');
    $endsAt = (new DateTimeImmutable('tomorrow 10:00', $timezone))->setTimezone($utc)->format('Y-m-d H:i:s');
    $slotInsert = $db->prepare(
        'INSERT INTO service_slots (service_id, starts_at_utc, ends_at_utc, capacity) VALUES (:service, :start, :end, 1)'
    );
    $slotInsert->execute(['service' => $serviceId, 'start' => $startsAt, 'end' => $endsAt]);
    $slotId = (int)$db->lastInsertId();
    $db->commit();

    $barrier = $root . '/storage/' . $prefix . '.start';
    $tempFiles[] = $barrier;
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    foreach ($userIds as $userId) {
        $resultFile = $root . '/storage/' . $prefix . '_' . $userId . '.result';
        $tempFiles[] = $resultFile;
        $command = [
            PHP_BINARY,
            __FILE__,
            '--worker',
            $root,
            (string)$userId,
            (string)$slotId,
            $barrier,
            bin2hex(random_bytes(16)),
            $resultFile,
        ];
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes, $root, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException('تعذر تشغيل عامل اختبار متوازٍ.');
        }
        fclose($pipes[0]);
        $processes[] = ['handle' => $process, 'pipes' => [$pipes[1], $pipes[2]], 'result' => $resultFile];
    }

    usleep(300_000);
    file_put_contents($barrier, 'go', LOCK_EX);
    $deadline = microtime(true) + 15;
    foreach ($processes as &$child) {
        do {
            $state = proc_get_status($child['handle']);
            if (!$state['running']) {
                break;
            }
            usleep(25_000);
        } while (microtime(true) < $deadline);
        if ($state['running']) {
            proc_terminate($child['handle']);
            throw new RuntimeException('انتهت مهلة عامل الاختبار.');
        }
        foreach ($child['pipes'] as $pipe) {
            fclose($pipe);
        }
        proc_close($child['handle']);
    }
    unset($child);

    $outcomes = array_map(
        static fn(array $child): string => is_file($child['result']) ? trim((string)file_get_contents($child['result'])) : 'NO_RESULT',
        $processes
    );
    $created = count(array_filter($outcomes, static fn(string $value): bool => str_starts_with($value, 'CREATED:')));
    $conflicts = count(array_filter($outcomes, static fn(string $value): bool => $value === 'HTTP:409'));
    $succeeded = $created === 1 && $conflicts === 1;
    echo 'نتيجتا الطلبين المتوازيين: ' . implode('، ', $outcomes) . PHP_EOL;
    echo 'حجز واحد فقط من أصل سعة 1: ' . ($succeeded ? 'ناجح' : 'فاشل') . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'فشل اختبار التزامن: ' . $exception->getMessage() . PHP_EOL);
} finally {
    foreach ($processes as $child) {
        if (is_resource($child['handle'])) {
            $state = proc_get_status($child['handle']);
            if ($state['running']) {
                proc_terminate($child['handle']);
            }
            foreach ($child['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            @proc_close($child['handle']);
        }
    }
    foreach ($tempFiles as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }

    if ($db->inTransaction()) {
        $db->rollBack();
    }
    if ($serviceId > 0 || $userIds) {
        $db->beginTransaction();
        if ($slotId > 0) {
            $bookingQuery = $db->prepare('SELECT id FROM bookings WHERE service_slot_id = :slot');
            $bookingQuery->execute(['slot' => $slotId]);
            $bookingIds = array_map('intval', $bookingQuery->fetchAll(PDO::FETCH_COLUMN));
            if ($bookingIds) {
                $marks = implode(',', array_fill(0, count($bookingIds), '?'));
                $events = $db->prepare("DELETE FROM booking_events WHERE booking_id IN ({$marks})");
                $events->execute($bookingIds);
                $bookingAudit = $db->prepare("DELETE FROM audit_logs WHERE entity_type = 'booking' AND entity_id IN ({$marks})");
                $bookingAudit->execute($bookingIds);
                $bookings = $db->prepare("DELETE FROM bookings WHERE id IN ({$marks})");
                $bookings->execute($bookingIds);
            }
            $slotAudit = $db->prepare("DELETE FROM audit_logs WHERE entity_type = 'service_slot' AND entity_id = :slot");
            $slotAudit->execute(['slot' => $slotId]);
            $slotDelete = $db->prepare('DELETE FROM service_slots WHERE id = :slot');
            $slotDelete->execute(['slot' => $slotId]);
        }
        if ($serviceId > 0) {
            $serviceAudit = $db->prepare("DELETE FROM audit_logs WHERE entity_type = 'service' AND entity_id = :service");
            $serviceAudit->execute(['service' => $serviceId]);
            $serviceDelete = $db->prepare('DELETE FROM services WHERE id = :service');
            $serviceDelete->execute(['service' => $serviceId]);
        }
        if ($userIds) {
            $marks = implode(',', array_fill(0, count($userIds), '?'));
            $actorAudit = $db->prepare("DELETE FROM audit_logs WHERE actor_user_id IN ({$marks})");
            $actorAudit->execute($userIds);
            $userDelete = $db->prepare("DELETE FROM users WHERE id IN ({$marks})");
            $userDelete->execute($userIds);
        }
        $db->commit();
    }
}

if (!$succeeded) {
    exit(1);
}
