<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

header('Access-Control-Allow-Origin: *'); // Restrict this to your deployed frontend domain before production.
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$path = preg_replace('#^/api#', '', rtrim($path, '/')) ?: '/';
$data = request_data();

try {
    if ($method === 'GET' && $path === '/health') json_response(['ok'=>true,'service'=>'SmartMess AI API']);

    if ($method === 'POST' && $path === '/auth/register') {
        require_fields($data, ['role','full_name','login_id','password']);
        if (!in_array($data['role'], ['student','manager'], true)) json_response(['error'=>'Only student and manager self-registration is allowed'],422);
        $stmt = db()->prepare('INSERT INTO users (role,full_name,login_id,email,phone,password_hash) VALUES (?,?,?,?,?,?)');
        $stmt->execute([$data['role'],$data['full_name'],$data['login_id'],$data['email'] ?? null,$data['phone'] ?? null,password_hash($data['password'], PASSWORD_DEFAULT)]);
        $id = (int)db()->lastInsertId();
        $token = issue_token($id);
        json_response(['user'=>['id'=>$id,'role'=>$data['role'],'full_name'=>$data['full_name'],'login_id'=>$data['login_id']],'token'=>$token],201);
    }

    if ($method === 'POST' && $path === '/auth/login') {
        require_fields($data, ['login_id','password']);
        $stmt = db()->prepare('SELECT * FROM users WHERE login_id=? OR email=? LIMIT 1');
        $stmt->execute([$data['login_id'],$data['login_id']]); $user=$stmt->fetch();
        if (!$user || !password_verify($data['password'],$user['password_hash'])) json_response(['error'=>'Invalid login credentials'],401);
        $token=issue_token((int)$user['id']);
        json_response(['user'=>['id'=>(int)$user['id'],'role'=>$user['role'],'full_name'=>$user['full_name'],'login_id'=>$user['login_id']],'token'=>$token]);
    }

    if ($method === 'POST' && $path === '/auth/logout') {
        $u=auth_user(); db()->prepare('DELETE FROM api_tokens WHERE id=?')->execute([$u['token_id']]); json_response(['ok'=>true]);
    }
    if ($method === 'GET' && $path === '/me') {
        $u=auth_user(); unset($u['token_id']); json_response(['user'=>$u,'membership'=>active_membership((int)$u['id'])]);
    }

    if ($method === 'PUT' && $path === '/me') {
        $u=auth_user();
        $name=trim((string)($data['full_name']??$u['full_name']));
        $phone=$data['phone']??$u['phone'];
        if($name==='')json_response(['error'=>'Full name cannot be empty'],422);
        db()->prepare('UPDATE users SET full_name=?,phone=? WHERE id=?')->execute([$name,$phone,$u['id']]);
        json_response(['ok'=>true]);
    }
    // Change password for the authenticated user.
    if ($method === 'POST' && $path === '/me/change-password') {
        $u = auth_user();

        $currentPassword = (string)($data['current_password'] ?? '');
        $newPassword = (string)($data['new_password'] ?? '');

        if ($currentPassword === '' || $newPassword === '') {
            json_response([
                'error' => 'Please provide both passwords.'
            ], 422);
        }

        if (strlen($newPassword) < 8) {
            json_response([
                'error' => 'New password must contain at least 8 characters.'
            ], 422);
        }

        if ($currentPassword === $newPassword) {
            json_response([
                'error' => 'New password must be different from the current password.'
            ], 422);
        }

        $stmt = db()->prepare(
            'SELECT password_hash FROM users WHERE id = ? LIMIT 1'
        );

        $stmt->execute([$u['id']]);
        $account = $stmt->fetch();

        if (
            !$account ||
            !password_verify(
                $currentPassword,
                $account['password_hash']
            )
        ) {
            json_response([
                'error' => 'Current password is incorrect.'
            ], 422);
        }

        $newHash = password_hash(
            $newPassword,
            PASSWORD_DEFAULT
        );

        db()->prepare(
            'UPDATE users SET password_hash = ? WHERE id = ?'
        )->execute([
            $newHash,
            $u['id']
        ]);

        json_response([
            'ok' => true,
            'message' => 'Password changed successfully.'
        ]);
    }
    if ($method === 'POST' && $path === '/staff') {
        $u = auth_user(['manager']);
        require_fields($data, ['full_name', 'staff_code', 'password']);
        if (isset($data['staff_role']) && $data['staff_role'] !== 'guard') {
            json_response(['error' => 'Only security guard accounts can be created here.'], 422);
        }

        $mess = manager_mess((int)$u['id']);
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO users (role,full_name,login_id,password_hash) VALUES (?,?,?,?)')
            ->execute(['guard', $data['full_name'], $data['staff_code'], password_hash($data['password'], PASSWORD_DEFAULT)]);
        $guardId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO mess_staff (mess_id,user_id,staff_role,staff_code,created_by) VALUES (?,?,?,?,?)')
            ->execute([$mess['id'], $guardId, 'guard', $data['staff_code'], $u['id']]);
        $pdo->commit();

        json_response([
            'user_id' => $guardId,
            'staff_code' => $data['staff_code'],
            'role' => 'guard'
        ], 201);
    }
        // List guard accounts belonging to the authenticated manager's mess.
    if ($method === 'GET' && $path === '/staff') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);

        $stmt = db()->prepare(
            'SELECT
                ms.id AS staff_record_id,
                ms.user_id,
                ms.staff_role,
                ms.staff_code,
                ms.created_at,
                u.full_name,
                u.login_id
             FROM mess_staff ms
             JOIN users u ON u.id = ms.user_id
             WHERE ms.mess_id = ? AND ms.staff_role = "guard"
             ORDER BY ms.created_at DESC'
        );

        $stmt->execute([$mess['id']]);

        json_response([
            'staff' => $stmt->fetchAll()
        ]);
    }
    if ($method === 'POST' && $path === '/messes') {
        $u=auth_user(['manager']); require_fields($data,['name']);
        $code = strtoupper(preg_replace('/[^A-Z0-9]/','',substr($data['name'],0,3))).'-'.random_int(1000,9999);
        $stmt=db()->prepare('INSERT INTO messes (manager_id,name,mess_code,address,capacity) VALUES (?,?,?,?,?)');
        $stmt->execute([$u['id'],$data['name'],$code,$data['address']??null,max(1,(int)($data['capacity']??50))]);
        json_response(['id'=>(int)db()->lastInsertId(),'mess_code'=>$code],201);
    }
    // Get the currently logged-in manager's mess.
    if ($method === 'GET' && $path === '/my-mess') {
        $u = auth_user(['manager']);

        // Find the manager's most recently created mess.
        $mess = manager_mess((int)$u['id']);

        $stmt = db()->prepare(
            'SELECT
                id,
                name,
                mess_code,
                address,
                capacity,
                (
                    SELECT COUNT(*)
                    FROM memberships mm
                    WHERE mm.mess_id = messes.id
                    AND mm.status = "active"
                ) AS active_members
            FROM messes
            WHERE id = ?
            LIMIT 1'
        );

        $stmt->execute([$mess['id']]);

        json_response([
            'mess' => $stmt->fetch()
        ]);
    }

    // Update the authenticated manager's mess information.
    if ($method === 'PUT' && $path === '/my-mess') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);

        $name = trim((string)($data['name'] ?? ''));
        $address = trim((string)($data['address'] ?? ''));

        $capacity = filter_var(
            $data['capacity'] ?? null,
            FILTER_VALIDATE_INT
        );

        $nameLength = function_exists('mb_strlen')
            ? mb_strlen($name, 'UTF-8')
            : strlen($name);

        $addressLength = function_exists('mb_strlen')
            ? mb_strlen($address, 'UTF-8')
            : strlen($address);

        if ($name === '') {
            json_response(['error' => 'Mess name cannot be empty.'], 422);
        }

        if ($nameLength > 150) {
            json_response(['error' => 'Mess name cannot exceed 150 characters.'], 422);
        }

        if ($addressLength > 255) {
            json_response(['error' => 'Address cannot exceed 255 characters.'], 422);
        }

        if ($capacity === false || $capacity < 1) {
            json_response(['error' => 'Capacity must be a whole number greater than zero.'], 422);
        }

        // Count the currently active members.
        $stmt = db()->prepare(
            'SELECT COUNT(*)
            FROM memberships
            WHERE mess_id = ? AND status = "active"'
        );

        $stmt->execute([(int)$mess['id']]);
        $activeMembers = (int)$stmt->fetchColumn();

        if ($capacity < $activeMembers) {
            json_response([
                'error' => "Capacity cannot be lower than the {$activeMembers} active members."
            ], 422);
        }

        // Update only the mess owned by this manager.
        db()->prepare(
            'UPDATE messes
            SET name = ?, address = ?, capacity = ?
            WHERE id = ? AND manager_id = ?'
        )->execute([
            $name,
            $address === '' ? null : $address,
            $capacity,
            (int)$mess['id'],
            (int)$u['id']
        ]);

        json_response([
            'ok' => true,
            'message' => 'Mess details updated successfully.'
        ]);
    }

    if ($method === 'GET' && preg_match('#^/messes/([A-Za-z0-9-]+)$#',$path,$m)) {
        $stmt=db()->prepare('SELECT id,name,mess_code,address,capacity,(SELECT COUNT(*) FROM memberships mm WHERE mm.mess_id=messes.id AND mm.status="active") AS active_members FROM messes WHERE mess_code=? LIMIT 1');$stmt->execute([$m[1]]);$mess=$stmt->fetch();
        if(!$mess)json_response(['error'=>'Mess ID not found'],404);json_response(['mess'=>$mess]);
    }
    if ($method === 'POST' && $path === '/messes/join') {
        $u=auth_user(['student']);require_fields($data,['mess_code']);
        if(active_membership((int)$u['id']))json_response(['error'=>'Leave your current mess before joining another'],409);
        $stmt=db()->prepare('SELECT * FROM messes WHERE mess_code=?');$stmt->execute([$data['mess_code']]);$mess=$stmt->fetch();if(!$mess)json_response(['error'=>'Mess not found'],404);
        $stmt=db()->prepare('INSERT INTO memberships (mess_id,user_id,status) VALUES (?,?,"pending") ON DUPLICATE KEY UPDATE status="pending"');$stmt->execute([$mess['id'],$u['id']]);
        notify_user((int)$mess['manager_id'],'New join request',$u['full_name'].' requested to join '.$mess['name']);json_response(['ok'=>true,'status'=>'pending'],201);
    }
    if ($method === 'POST' && $path === '/messes/leave') {
        $u=auth_user(['student']);$mm=active_membership((int)$u['id']);if(!$mm)json_response(['error'=>'No active mess'],404);
        db()->prepare('UPDATE memberships SET status="left",left_at=NOW() WHERE id=?')->execute([$mm['id']]);json_response(['ok'=>true,'history_preserved'=>true]);
    }
    if ($method === 'GET' && preg_match('#^/messes/(\d+)/join-requests$#',$path,$m)) {
        $u=auth_user(['manager']);$mess=manager_mess((int)$u['id'],(int)$m[1]);
        $stmt=db()->prepare('SELECT mm.id AS membership_id,u.full_name,u.login_id,mm.created_at FROM memberships mm JOIN users u ON u.id=mm.user_id WHERE mm.mess_id=? AND mm.status="pending" ORDER BY mm.created_at');
        $stmt->execute([$mess['id']]);json_response(['requests'=>$stmt->fetchAll()]);
    }
    if ($method === 'POST' && preg_match('#^/join-requests/(\d+)/review$#',$path,$m)) {
        $u=auth_user(['manager']);require_fields($data,['decision']);
        if(!in_array($data['decision'],['approve','reject'],true))json_response(['error'=>'Decision must be approve or reject'],422);
        $stmt=db()->prepare('SELECT mm.id,mm.user_id,mm.mess_id,me.name FROM memberships mm JOIN messes me ON me.id=mm.mess_id WHERE mm.id=? AND me.manager_id=? AND mm.status="pending"');
        $stmt->execute([(int)$m[1],$u['id']]);$request=$stmt->fetch();if(!$request)json_response(['error'=>'Join request not found'],404);
        $status=$data['decision']==='approve'?'active':'rejected';
        db()->prepare('UPDATE memberships SET status=?,joined_at=IF(?="active",NOW(),joined_at) WHERE id=?')->execute([$status,$status,$request['id']]);
        notify_user((int)$request['user_id'],'Mess join request '.$data['decision'],$data['decision']==='approve'?'You joined '.$request['name']:'Your request to join '.$request['name'].' was rejected.');
        json_response(['ok'=>true,'status'=>$status]);
    }
    if ($method === 'POST' && preg_match('#^/members/(\d+)/remove$#',$path,$m)) {
        $u=auth_user(['manager']);$stmt=db()->prepare('SELECT mm.id FROM memberships mm JOIN messes me ON me.id=mm.mess_id WHERE mm.id=? AND me.manager_id=? AND mm.status="active"');$stmt->execute([(int)$m[1],$u['id']]);if(!$stmt->fetch())json_response(['error'=>'Active member not found'],404);
        db()->prepare('UPDATE memberships SET status="removed",left_at=NOW() WHERE id=?')->execute([(int)$m[1]]);json_response(['ok'=>true,'history_preserved'=>true]);
    }
    if ($method === 'GET' && preg_match('#^/messes/(\d+)/members$#', $path, $m)) {
        $u = auth_user(['manager']);

        $mess = manager_mess(
            (int)$u['id'],
            (int)$m[1]
        );

        $stmt = db()->prepare(
            'SELECT
                mm.id,
                mm.user_id,
                mm.room_label,
                mm.monthly_rent,
                mm.status,
                mm.created_at,
                mm.joined_at,
                u.full_name,
                u.login_id,
                u.email,
                u.phone
            FROM memberships mm
            JOIN users u ON u.id = mm.user_id
            WHERE mm.mess_id = ?
            ORDER BY mm.created_at DESC'
        );

        $stmt->execute([$mess['id']]);

        json_response([
            'members' => $stmt->fetchAll()
        ]);
    }
    if ($method === 'POST' && preg_match('#^/members/(\d+)/rent$#',$path,$m)) {
        $u=auth_user(['manager']);require_fields($data,['monthly_rent']);$stmt=db()->prepare('SELECT mm.id FROM memberships mm JOIN messes me ON me.id=mm.mess_id WHERE mm.id=? AND me.manager_id=?');$stmt->execute([(int)$m[1],$u['id']]);if(!$stmt->fetch())json_response(['error'=>'Member not found'],404);
        db()->prepare('UPDATE memberships SET monthly_rent=? WHERE id=?')->execute([(float)$data['monthly_rent'],(int)$m[1]]);json_response(['ok'=>true]);
    }
    // Manager assigns or updates a student's room number.
    if ($method === 'POST' && preg_match('#^/members/(\d+)/room$#', $path, $m)) {
        $u = auth_user(['manager']);

        $membershipId = (int)$m[1];

        $roomLabel = trim(
            (string)($data['room_label'] ?? '')
        );

        if (strlen($roomLabel) > 30) {
            json_response([
                'error' => 'Room number must be 30 characters or fewer.'
            ], 422);
        }

        // Verify that this active student belongs to this manager's mess.
        $stmt = db()->prepare(
            'SELECT mm.id
            FROM memberships mm
            JOIN messes me ON me.id = mm.mess_id
            WHERE mm.id = ?
            AND me.manager_id = ?
            AND mm.status = "active"
            LIMIT 1'
        );

        $stmt->execute([
            $membershipId,
            $u['id']
        ]);

        if (!$stmt->fetch()) {
            json_response([
                'error' => 'Active student not found in your mess.'
            ], 404);
        }

        db()->prepare(
            'UPDATE memberships
            SET room_label = ?
            WHERE id = ?'
        )->execute([
            $roomLabel,
            $membershipId
        ]);

        json_response([
            'ok' => true,
            'room_label' => $roomLabel
        ]);
    }
    if ($method === 'POST' && $path === '/rent-payments') {

        $u = auth_user(['student']);

        $mm = active_membership((int)$u['id']);

        if (!$mm) {
            json_response([
                'error' => 'Join a mess first'
            ], 409);
        }

        require_fields($data, [
            'bill_month',
            'method',
            'transaction_id'
        ]);

        // Always use the rent assigned by the manager.
        // Never trust the amount supplied by the student.
        $amount = (float)$mm['monthly_rent'];

        if ($amount <= 0) {
            json_response([
                'error' => 'Your manager has not assigned your rent yet.'
            ], 409);
        }

        $billMonth = (string)$data['bill_month'];

        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $billMonth)) {
            json_response([
                'error' => 'Invalid payment month. Use YYYY-MM.'
            ], 422);
        }

        $methodName = trim((string)$data['method']);
        $transactionId = trim((string)$data['transaction_id']);

        $stmt = db()->prepare(
            'INSERT INTO rent_payments
            (membership_id, bill_month, amount, method, transaction_id)
            VALUES (?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $mm['id'],
            $billMonth,
            $amount,
            $methodName,
            $transactionId
        ]);

        json_response([
            'id' => (int)db()->lastInsertId(),
            'amount' => $amount,
            'status' => 'submitted'
        ], 201);
    }

    if ($method === 'POST' && preg_match('#^/rent-payments/(\d+)/review$#',$path,$m)) {
        $u=auth_user(['manager']);require_fields($data,['decision']);if(!in_array($data['decision'],['approved','rejected'],true))json_response(['error'=>'Decision must be approved or rejected'],422);
        $stmt=db()->prepare('UPDATE rent_payments rp JOIN memberships mm ON mm.id=rp.membership_id JOIN messes me ON me.id=mm.mess_id SET rp.status=?,rp.reviewed_by=?,rp.reviewed_at=NOW() WHERE rp.id=? AND me.manager_id=?');$stmt->execute([$data['decision'],$u['id'],(int)$m[1],$u['id']]);if(!$stmt->rowCount())json_response(['error'=>'Payment not found'],404);json_response(['ok'=>true,'status'=>$data['decision']]);
    }
    
    if ($method === 'POST' && $path === '/expenses') {

        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);

        require_fields($data, [
            'expense_type',
            'amount',
            'bill_month'
        ]);

        $expenseType = trim((string)$data['expense_type']);
        $amountInput = $data['amount'];
        $billMonth = (string)$data['bill_month'];

        if ($expenseType === '') {
            json_response(['error' => 'Expense type is required'], 422);
        }

        if (!is_numeric($amountInput) || (float)$amountInput <= 0) {
            json_response(['error' => 'Amount must be greater than zero'], 422);
        }

        $amount = round((float)$amountInput, 2);

        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $billMonth)) {
            json_response(['error' => 'Invalid bill month. Use YYYY-MM'], 422);
        }

        $pdo = db();
        $pdo->beginTransaction();

        try {
            // Get the active members who will share this expense.
            $stmt = $pdo->prepare(
                'SELECT id FROM memberships
                WHERE mess_id = ? AND status = "active"
                ORDER BY id'
            );

            $stmt->execute([$mess['id']]);
            $members = $stmt->fetchAll(PDO::FETCH_COLUMN);

            $count = count($members);

            if ($count === 0) {
                $pdo->rollBack();

                json_response([
                    'error' => 'No active members available to distribute this expense.'
                ], 409);
            }

            // Save the main expense.
            $pdo->prepare(
                'INSERT INTO expenses
                (mess_id, expense_type, amount, bill_month, created_by)
                VALUES (?, ?, ?, ?, ?)'
            )->execute([
                $mess['id'],
                $expenseType,
                $amount,
                $billMonth,
                $u['id']
            ]);

            $expenseId = (int)$pdo->lastInsertId();

            // Divide the amount into cents so that the total shares
            // add up exactly to the original expense.
            $totalCents = (int)round($amount * 100);

            $baseShare = intdiv($totalCents, $count);
            $remainder = $totalCents % $count;

            $insertShare = $pdo->prepare(
                'INSERT INTO expense_shares
                (expense_id, membership_id, share_amount)
                VALUES (?, ?, ?)'
            );

            foreach ($members as $index => $membershipId) {
                $shareCents = $baseShare +
                    ($index < $remainder ? 1 : 0);

                $shareAmount = $shareCents / 100;

                $insertShare->execute([
                    $expenseId,
                    $membershipId,
                    number_format($shareAmount, 2, '.', '')
                ]);
            }

            $pdo->commit();

            json_response([
                'id' => $expenseId,
                'member_count' => $count,
                'allocated_total' => $amount,
                'average_share' => round($amount / $count, 2),
                'message' => 'Expense distributed successfully'
            ], 201);

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }


    if ($method === 'GET' && $path === '/expenses') {

        $u = auth_user(['manager', 'student']);

        // Manager sees all expenses and distribution summaries.
        if ($u['role'] === 'manager') {

            $mess = manager_mess((int)$u['id']);

            $stmt = db()->prepare(
                'SELECT
                    e.id,
                    e.expense_type,
                    e.amount,
                    e.bill_month,
                    e.created_at,
                    COUNT(es.id) AS member_count,
                    COALESCE(SUM(es.share_amount), 0) AS allocated_total
                FROM expenses e
                LEFT JOIN expense_shares es
                    ON es.expense_id = e.id
                WHERE e.mess_id = ?
                GROUP BY
                    e.id,
                    e.expense_type,
                    e.amount,
                    e.bill_month,
                    e.created_at
                ORDER BY e.bill_month DESC, e.id DESC'
            );

            $stmt->execute([$mess['id']]);

            json_response([
                'expenses' => $stmt->fetchAll()
            ]);
        }

        // Student sees only the expenses allocated to their
        // own active membership.
        $mm = active_membership((int)$u['id']);

        if (!$mm) {
            json_response(['expenses' => []]);
        }

        $stmt = db()->prepare(
            'SELECT
                e.id,
                e.expense_type,
                e.amount,
                e.bill_month,
                e.created_at,
                es.share_amount AS my_share
            FROM expenses e
            JOIN expense_shares es
                ON es.expense_id = e.id
            WHERE e.mess_id = ?
            AND es.membership_id = ?
            ORDER BY e.bill_month DESC, e.id DESC'
        );

        $stmt->execute([
            $mm['mess_id'],
            $mm['id']
        ]);

        json_response([
            'expenses' => $stmt->fetchAll()
        ]);
    }

    // Submit the remaining shared-bill balance.
    if ($method === 'POST' && $path === '/expense-payments') {

        $u = auth_user(['student']);

        $mm = active_membership((int)$u['id']);

        if (!$mm) {
            json_response(['error' => 'Join a mess first'], 409);
        }

        require_fields($data, [
            'bill_month',
            'method',
            'transaction_id'
        ]);

        $billMonth = (string)$data['bill_month'];
        $methodName = trim((string)$data['method']);
        $transactionId = trim((string)$data['transaction_id']);

        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $billMonth)) {
            json_response(['error' => 'Invalid bill month. Use YYYY-MM.'], 422);
        }

        if (!in_array($methodName, ['bKash', 'Nagad', 'Rocket', 'Cash'], true)) {
            json_response(['error' => 'Invalid payment method.'], 422);
        }

        if ($transactionId === '') {
            json_response(['error' => 'Payment reference is required.'], 422);
        }

        $pdo = db();

        // Calculate the total shared bills allocated to this student.
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(es.share_amount), 0)
            FROM expense_shares es
            JOIN expenses e ON e.id = es.expense_id
            WHERE es.membership_id = ?
            AND e.bill_month = ?'
        );

        $stmt->execute([$mm['id'], $billMonth]);

        $totalDue = round((float)$stmt->fetchColumn(), 2);

        if ($totalDue <= 0) {
            json_response([
                'error' => 'No shared bills found for this month.'
            ], 409);
        }

        // Calculate how much has already been approved.
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(amount), 0)
            FROM expense_payments
            WHERE membership_id = ?
            AND bill_month = ?
            AND status = "approved"'
        );

        $stmt->execute([$mm['id'], $billMonth]);

        $alreadyPaid = round((float)$stmt->fetchColumn(), 2);

        // Calculate the outstanding balance.
        $remaining = round($totalDue - $alreadyPaid, 2);

        if ($remaining <= 0) {
            json_response([
                'error' => 'All shared bills for this month are already paid.'
            ], 409);
        }

        // Do not allow multiple unresolved submissions.
        $stmt = $pdo->prepare(
            'SELECT id
            FROM expense_payments
            WHERE membership_id = ?
            AND bill_month = ?
            AND status = "submitted"
            LIMIT 1'
        );

        $stmt->execute([$mm['id'], $billMonth]);

        if ($stmt->fetch()) {
            json_response([
                'error' => 'A shared-bill payment is already awaiting manager approval.'
            ], 409);
        }

        // Only charge the remaining balance.
        $stmt = $pdo->prepare(
            'INSERT INTO expense_payments
            (membership_id, bill_month, amount, method, transaction_id)
            VALUES (?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $mm['id'],
            $billMonth,
            $remaining,
            $methodName,
            $transactionId
        ]);

        json_response([
            'id' => (int)$pdo->lastInsertId(),
            'total_due' => $totalDue,
            'already_paid' => $alreadyPaid,
            'amount' => $remaining,
            'status' => 'submitted'
        ], 201);
    }

    // Get shared-bill payment history.
    if ($method === 'GET' && $path === '/expense-payments') {

        $u = auth_user(['manager', 'student']);

        if ($u['role'] === 'manager') {

            $mess = manager_mess((int)$u['id']);

            $stmt = db()->prepare(
                'SELECT
                    ep.id,
                    ep.bill_month,
                    ep.amount,
                    ep.method,
                    ep.transaction_id,
                    ep.status,
                    ep.created_at,
                    ep.reviewed_at,
                    u.full_name,
                    u.login_id
                FROM expense_payments ep
                JOIN memberships mm ON mm.id = ep.membership_id
                JOIN users u ON u.id = mm.user_id
                WHERE mm.mess_id = ?
                ORDER BY ep.created_at DESC'
            );

            $stmt->execute([$mess['id']]);

        } else {

            $mm = active_membership((int)$u['id']);

            if (!$mm) {
                json_response(['payments' => []]);
            }

            $stmt = db()->prepare(
                'SELECT
                    id,
                    bill_month,
                    amount,
                    method,
                    transaction_id,
                    status,
                    created_at,
                    reviewed_at
                FROM expense_payments
                WHERE membership_id = ?
                ORDER BY created_at DESC'
            );

            $stmt->execute([$mm['id']]);
        }

        json_response([
            'payments' => $stmt->fetchAll()
        ]);
    }


    // Manager approves or rejects a shared-bill payment.
    if (
        $method === 'POST' && preg_match('#^/expense-payments/(\d+)/review$#', $path, $m)
    ) {

        $u = auth_user(['manager']);

        require_fields($data, ['decision']);

        $decision = $data['decision'];

        if (!in_array($decision, ['approved', 'rejected'], true)) {
            json_response([
                'error' => 'Decision must be approved or rejected.'
            ], 422);
        }

        $pdo = db();
        $mess = manager_mess((int)$u['id']);

        // Confirm that this payment belongs to the manager's mess.
        $stmt = $pdo->prepare(
            'SELECT
                ep.id,
                ep.status,
                mm.user_id
            FROM expense_payments ep
            JOIN memberships mm ON mm.id = ep.membership_id
            WHERE ep.id = ?
            AND mm.mess_id = ?
            LIMIT 1'
        );

        $stmt->execute([
            (int)$m[1],
            $mess['id']
        ]);

        $payment = $stmt->fetch();

        if (!$payment) {
            json_response([
                'error' => 'Payment not found.'
            ], 404);
        }

        if ($payment['status'] !== 'submitted') {
            json_response([
                'error' => 'This payment has already been reviewed.'
            ], 409);
        }

        $stmt = $pdo->prepare(
            'UPDATE expense_payments
            SET status = ?, reviewed_by = ?, reviewed_at = NOW()
            WHERE id = ? AND status = "submitted"'
        );

        $stmt->execute([
            $decision,
            $u['id'],
            (int)$m[1]
        ]);

        if (!$stmt->rowCount()) {
            json_response([
                'error' => 'Payment could not be updated.'
            ], 409);
        }

        notify_user(
            (int)$payment['user_id'],
            'Shared bill payment ' . $decision,
            $decision === 'approved'
                ? 'Your shared bill payment has been approved.'
                : 'Your shared bill payment was rejected. Please contact your manager.'
        );

        json_response([
            'ok' => true,
            'status' => $decision
        ]);
    }


    if ($method === 'POST' && $path === '/meal-plans') {
        $u = auth_user(['student']);
        $mm = active_membership((int)$u['id']);

        if (!$mm) {
            json_response(['error' => 'Join a mess first'], 409);
        }

        require_fields($data, ['plan_date']);

        // Use Bangladesh time for the meal-plan deadline.
        $timezone = new DateTimeZone('Asia/Dhaka');
        $dateString = (string)$data['plan_date'];

        // Validate the selected meal date.
        $mealDate = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $dateString,
            $timezone
        );

        if (!$mealDate || $mealDate->format('Y-m-d') !== $dateString) {
            json_response(['error' => 'Invalid meal date. Use YYYY-MM-DD.'], 422);
        }

        // Deadline: 9:00 PM on the day before the meal.
        $deadline = $mealDate->modify('-1 day')->setTime(21, 0, 0);
        $now = new DateTimeImmutable('now', $timezone);

        if ($now >= $deadline) {
            json_response([
                'error' => 'Meal-plan deadline has passed. Plans must be submitted by 9:00 PM on the previous day. Contact your manager for changes.'
            ], 409);
        }

        $stmt = db()->prepare(
            'INSERT INTO meal_plans
            (membership_id, plan_date, breakfast, lunch, dinner)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
            breakfast = VALUES(breakfast),
            lunch = VALUES(lunch),
            dinner = VALUES(dinner)'
        );

        $stmt->execute([
            $mm['id'],
            $dateString,
            (int)($data['breakfast'] ?? 0),
            (int)($data['lunch'] ?? 0),
            (int)($data['dinner'] ?? 0)
        ]);

        json_response(['ok' => true]);
    }
    if ($method === 'GET' && $path === '/meal-plans') {
        $u=auth_user();
        $mm=active_membership((int)$u['id']);
        if($u['role']==='manager'){
            $mess=manager_mess((int)$u['id']);
        $stmt = db()->prepare(
            'SELECT mp.*, u.full_name
            FROM meal_plans mp
            JOIN memberships mm ON mm.id = mp.membership_id
            JOIN users u ON u.id = mm.user_id
            WHERE mm.mess_id = ?
            AND mm.status = "active"
            ORDER BY mp.plan_date DESC'
        );
        $stmt->execute([$mess['id']]);}elseif($mm){$stmt=db()->prepare('SELECT * FROM meal_plans WHERE membership_id=? ORDER BY plan_date DESC');$stmt->execute([$mm['id']]);}else json_response(['plans'=>[]]);json_response(['plans'=>$stmt->fetchAll()]);
    }
    if ($method === 'POST' && $path === '/menus') {
        $u=auth_user(['manager']);$mess=manager_mess((int)$u['id']);require_fields($data,['menu_date']);$stmt=db()->prepare('INSERT INTO menus (mess_id,menu_date,breakfast,lunch,dinner,updated_by) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE breakfast=VALUES(breakfast),lunch=VALUES(lunch),dinner=VALUES(dinner),updated_by=VALUES(updated_by)');$stmt->execute([$mess['id'],$data['menu_date'],$data['breakfast']??'',$data['lunch']??'',$data['dinner']??'',$u['id']]);json_response(['ok'=>true]);
    }
    if ($method === 'GET' && $path === '/menus') {
        $u=auth_user();$mm=active_membership((int)$u['id']);
        if($u['role']==='manager')$mess=manager_mess((int)$u['id']);elseif($mm)$mess=['id'=>$mm['mess_id']];else json_response(['menus'=>[]]);
        $stmt=db()->prepare('SELECT menu_date,breakfast,lunch,dinner FROM menus WHERE mess_id=? ORDER BY menu_date DESC');$stmt->execute([$mess['id']]);json_response(['menus'=>$stmt->fetchAll()]);
    }
    if ($method === 'GET' && $path === '/cleaning-duties') {
        $u=auth_user();$mm=active_membership((int)$u['id']);
        if($u['role']==='manager')$mess=manager_mess((int)$u['id']);elseif($mm)$mess=['id'=>$mm['mess_id']];else json_response(['duties'=>[]]);
        $stmt=db()->prepare('SELECT cd.*,u.full_name FROM cleaning_duties cd LEFT JOIN memberships mm ON mm.id=cd.membership_id LEFT JOIN users u ON u.id=mm.user_id WHERE cd.mess_id=? ORDER BY duty_date');$stmt->execute([$mess['id']]);json_response(['duties'=>$stmt->fetchAll()]);
    }
    if ($method === 'GET' && $path === '/rent-payments') {
        $u=auth_user();
        if($u['role']==='manager'){$mess=manager_mess((int)$u['id']);$sql='SELECT rp.*,u.full_name FROM rent_payments rp JOIN memberships mm ON mm.id=rp.membership_id JOIN users u ON u.id=mm.user_id WHERE mm.mess_id=? ORDER BY rp.created_at DESC';$params=[$mess['id']];}
        else {$mm=active_membership((int)$u['id']);if(!$mm)json_response(['payments'=>[]]);$sql='SELECT * FROM rent_payments WHERE membership_id=? ORDER BY created_at DESC';$params=[$mm['id']];}
        $stmt=db()->prepare($sql);$stmt->execute($params);json_response(['payments'=>$stmt->fetchAll()]);
    }
    if ($method === 'GET' && $path === '/issues') {
        $u = auth_user();

        if ($u['role'] === 'manager') {
            $mess = manager_mess((int)$u['id']);

            // Keep the manager's existing issue list unchanged.
            $sql = 'SELECT i.*, u.full_name
                    FROM issues i
                    JOIN memberships mm ON mm.id = i.membership_id
                    JOIN users u ON u.id = mm.user_id
                    WHERE i.mess_id = ?
                    ORDER BY i.created_at DESC';

            $params = [$mess['id']];
        } else {
            $mm = active_membership((int)$u['id']);

            if (!$mm) {
                json_response(['issues' => []]);
            }

            // Students see their own reports and the latest manager reply.
            $sql = 'SELECT
                        i.*,
                        (
                            SELECT ir.reply
                            FROM issue_replies ir
                            WHERE ir.issue_id = i.id
                            ORDER BY ir.id DESC
                            LIMIT 1
                        ) AS manager_reply
                    FROM issues i
                    WHERE i.membership_id = ?
                    ORDER BY i.created_at DESC';

            $params = [$mm['id']];
        }

        $stmt = db()->prepare($sql);
        $stmt->execute($params);

        json_response(['issues' => $stmt->fetchAll()]);
    }
    // Get notifications for the authenticated user.
    if ($method === 'GET' && $path === '/notifications') {
        $u = auth_user();

        $stmt = db()->prepare(
            'SELECT *
            FROM notifications
            WHERE user_id = ?
            ORDER BY created_at DESC
            LIMIT 100'
        );

        $stmt->execute([$u['id']]);

        json_response([
            'notifications' => $stmt->fetchAll()
        ]);
    }

// Mark one notification as read.
// A user can only mark their own notification as read.
if (
    $method === 'POST' &&
    preg_match('#^/notifications/(\d+)/read$#', $path, $m)
) {
    $u = auth_user();

    $notificationId = (int)$m[1];

    $stmt = db()->prepare(
        'SELECT id
         FROM notifications
         WHERE id = ? AND user_id = ?
         LIMIT 1'
    );

    $stmt->execute([
        $notificationId,
        $u['id']
    ]);

    $notification = $stmt->fetch();

    if (!$notification) {
        json_response([
            'error' => 'Notification not found'
        ], 404);
    }

    $stmt = db()->prepare(
        'UPDATE notifications
         SET read_at = COALESCE(read_at, NOW())
         WHERE id = ? AND user_id = ?'
    );

    $stmt->execute([
        $notificationId,
        $u['id']
    ]);

    json_response([
        'ok' => true,
        'notification_id' => $notificationId
    ]);
}
        // Active students assigned to the authenticated guard's mess.
    if ($method === 'GET' && $path === '/guard/members') {
        $u = auth_user(['guard']);

        $staffStmt = db()->prepare(
            'SELECT mess_id
             FROM mess_staff
             WHERE user_id = ? AND staff_role = "guard"
             LIMIT 1'
        );

        $staffStmt->execute([$u['id']]);
        $staff = $staffStmt->fetch();

        if (!$staff) {
            json_response([
                'error' => 'Guard is not assigned to a mess.'
            ], 403);
        }

        $stmt = db()->prepare(
            'SELECT
                mm.id AS membership_id,
                u.full_name,
                u.login_id,
                mm.room_label
             FROM memberships mm
             JOIN users u ON u.id = mm.user_id
             WHERE mm.mess_id = ?
               AND mm.status = "active"
             ORDER BY u.full_name'
        );

        $stmt->execute([$staff['mess_id']]);

        json_response([
            'members' => $stmt->fetchAll()
        ]);
    }
    if ($method === 'GET' && $path === '/gate-events') {
        $u = auth_user(['manager', 'guard', 'student']);

        if ($u['role'] === 'manager') {
            $mess = manager_mess((int)$u['id']);
            $where = 'er.mess_id = ?';
            $params = [$mess['id']];
        } elseif ($u['role'] === 'guard') {
            $stmt = db()->prepare(
                'SELECT mess_id FROM mess_staff
                WHERE user_id = ? AND staff_role = "guard"
                LIMIT 1'
            );
            $stmt->execute([$u['id']]);
            $row = $stmt->fetch();

            if (!$row) {
                json_response(['records' => []]);
            }

            $where = 'er.mess_id = ?';
            $params = [$row['mess_id']];
        } else {
            // Students can see only records belonging to their own active membership.
            $membership = active_membership((int)$u['id']);

            if (!$membership) {
                json_response(['records' => []]);
            }

            $where = 'er.membership_id = ?';
            $params = [$membership['id']];
        }

        $stmt = db()->prepare(
            'SELECT
                er.*,
                u.full_name AS student_name,
                gu.full_name AS guard_name
            FROM entry_exit_records er
            JOIN memberships mm ON mm.id = er.membership_id
            JOIN users u ON u.id = mm.user_id
            JOIN users gu ON gu.id = er.recorded_by
            WHERE ' . $where . '
            ORDER BY er.occurred_at DESC
            LIMIT 200'
        );

        $stmt->execute($params);

        json_response(['records' => $stmt->fetchAll()]);
    }
            // Manager-only audit history for gate-event corrections.
    if ($method === 'GET' && $path === '/gate-events/audit') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);

        $stmt = db()->prepare(
            'SELECT
                al.id,
                al.entity_id AS record_id,
                al.old_value,
                al.new_value,
                al.reason,
                al.created_at,
                actor.full_name AS actor_name,
                student.full_name AS student_name
             FROM audit_logs al
             JOIN entry_exit_records er
                ON er.id = al.entity_id
             JOIN messes me
                ON me.id = er.mess_id
             JOIN users actor
                ON actor.id = al.actor_id
             JOIN memberships mm
                ON mm.id = er.membership_id
             JOIN users student
                ON student.id = mm.user_id
             WHERE me.id = ?
               AND al.entity_type = "entry_exit_record"
               AND al.action = "correct"
             ORDER BY al.created_at DESC
             LIMIT 200'
        );

        $stmt->execute([$mess['id']]);

        json_response([
            'audit_logs' => $stmt->fetchAll()
        ]);
    }
    if ($method === 'GET' && $path === '/predictions') {
        $u=auth_user(['manager','kitchen']);
        if($u['role']==='manager')$mess=manager_mess((int)$u['id']);else {$stmt=db()->prepare('SELECT mess_id FROM mess_staff WHERE user_id=? AND staff_role="kitchen" LIMIT 1');$stmt->execute([$u['id']]);$row=$stmt->fetch();if(!$row)json_response(['predictions'=>[]]);$mess=['id'=>$row['mess_id']];}
        $stmt=db()->prepare('SELECT * FROM predictions WHERE mess_id=? ORDER BY target_date DESC');$stmt->execute([$mess['id']]);json_response(['predictions'=>$stmt->fetchAll()]);
    }

    // Generate AI predictions for breakfast, lunch and dinner.
    if ($method === 'POST' && $path === '/predictions/generate') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);

        require_fields($data, ['target_date']);

        $targetDate = (string)$data['target_date'];
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $targetDate);

        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $targetDate) {
            json_response(['error' => 'Invalid target date. Use YYYY-MM-DD.'], 422);
        }

        $pdo = db();

        // Count active members.
        $memberStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM memberships
             WHERE mess_id = ? AND status = "active"'
        );
        $memberStmt->execute([$mess['id']]);
        $activeMembers = (int)$memberStmt->fetchColumn();

        if ($activeMembers < 1) {
            json_response(['error' => 'Your mess has no active members.'], 409);
        }

        // Count students who planned each meal on the target date.
        $planStmt = $pdo->prepare(
            'SELECT
                COALESCE(SUM(mp.breakfast), 0) AS breakfast_count,
                COALESCE(SUM(mp.lunch), 0) AS lunch_count,
                COALESCE(SUM(mp.dinner), 0) AS dinner_count
             FROM meal_plans mp
             JOIN memberships mm ON mm.id = mp.membership_id
             WHERE mm.mess_id = ?
               AND mm.status = "active"
               AND mp.plan_date = ?'
        );
        $planStmt->execute([$mess['id'], $targetDate]);
        $planned = $planStmt->fetch() ?: [];

        // Get historical meals that have actual counts.
        $historyStmt = $pdo->prepare(
            'SELECT meal_date, meal_type, planned_count, actual_count
             FROM meal_records
             WHERE mess_id = ?
               AND meal_date < ?
               AND actual_count IS NOT NULL
             ORDER BY meal_date DESC
             LIMIT 180'
        );
        $historyStmt->execute([$mess['id'], $targetDate]);
        $historyRows = $historyStmt->fetchAll();

        $history = [];

        foreach ($historyRows as $row) {
            $history[] = [
                'meal_date' => $row['meal_date'],
                'meal_type' => $row['meal_type'],
                'planned_count' => (int)$row['planned_count'],
                'actual_count' => (int)$row['actual_count'],
                'active_members' => $activeMembers
            ];
        }

        // Python AI service address.
        $aiBaseUrl = rtrim(
            getenv('AI_SERVICE_URL') ?: 'http://127.0.0.1:8001',
            '/'
        );

        $saveStmt = $pdo->prepare(
            'INSERT INTO predictions
             (mess_id, target_date, meal_type, planned_count,
              predicted_count, range_low, range_high, model_label)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                planned_count = VALUES(planned_count),
                predicted_count = VALUES(predicted_count),
                range_low = VALUES(range_low),
                range_high = VALUES(range_high),
                model_label = VALUES(model_label)'
        );

        $results = [];

        foreach (['breakfast', 'lunch', 'dinner'] as $mealType) {
            $plannedCount = (int)($planned[$mealType . '_count'] ?? 0);

            $payload = [
                'target_date' => $targetDate,
                'meal_type' => $mealType,
                'planned_count' => $plannedCount,
                'active_members' => $activeMembers,
                'history' => $history
            ];

            $ch = curl_init($aiBaseUrl . '/predict');

            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json'
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 20
            ]);

            $response = curl_exec($ch);
            $curlError = curl_error($ch);
            $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

            curl_close($ch);

            if ($response === false) {
                json_response([
                    'error' => 'Could not connect to the Python AI service.',
                    'detail' => $curlError
                ], 503);
            }

            $prediction = json_decode($response, true);

            if (
                $httpStatus < 200 ||
                $httpStatus >= 300 ||
                !is_array($prediction) ||
                !isset(
                    $prediction['predicted_count'],
                    $prediction['range_low'],
                    $prediction['range_high'],
                    $prediction['model_label']
                )
            ) {
                json_response([
                    'error' => 'The AI service returned an invalid prediction.',
                    'detail' => $response
                ], 502);
            }

            // Save the prediction in MySQL.
            $saveStmt->execute([
                $mess['id'],
                $targetDate,
                $mealType,
                $plannedCount,
                $prediction['predicted_count'],
                $prediction['range_low'],
                $prediction['range_high'],
                $prediction['model_label']
            ]);

            $results[] = $prediction;
        }

        json_response([
            'ok' => true,
            'active_members' => $activeMembers,
            'predictions' => $results
        ]);
    }

    // Return actual meal records for the manager's mess.
    if ($method === 'GET' && $path === '/meal-records') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);

        $stmt = db()->prepare(
            'SELECT meal_date, meal_type, planned_count,
                    actual_count, created_at
             FROM meal_records
             WHERE mess_id = ?
             ORDER BY meal_date DESC, meal_type
             LIMIT 180'
        );

        $stmt->execute([$mess['id']]);

        json_response([
            'records' => $stmt->fetchAll()
        ]);
    }

    if ($method === 'POST' && $path === '/meal-records/actual') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);

        require_fields($data, ['meal_date', 'meal_type', 'actual_count']);

        $mealDate = (string)$data['meal_date'];
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $mealDate);

        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $mealDate) {
            json_response(['error' => 'Invalid meal date.'], 422);
        }

        if ($mealDate > date('Y-m-d')) {
            json_response([
                'error' => 'Actual meal counts can only be saved on or after the meal date.'
            ], 422);
        }

        $actualCount = filter_var(
            $data['actual_count'],
            FILTER_VALIDATE_INT
        );

        if ($actualCount === false || $actualCount < 0) {
            json_response(['error' => 'Invalid actual meal count.'], 422);
        }

        $memberStmt = db()->prepare(
            'SELECT COUNT(*) FROM memberships
             WHERE mess_id = ? AND status = "active"'
        );
        $memberStmt->execute([$mess['id']]);
        $activeMembers = (int)$memberStmt->fetchColumn();

        if ($actualCount > $activeMembers) {
            json_response([
                'error' => 'Actual meal count cannot exceed active members.'
            ], 422);
        }

        $plannedCount = (int)($data['planned_count'] ?? 0);

        $stmt = db()->prepare(
            'INSERT INTO meal_records
             (mess_id, meal_date, meal_type, planned_count, actual_count, recorded_by)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                planned_count = VALUES(planned_count),
                actual_count = VALUES(actual_count),
                recorded_by = VALUES(recorded_by)'
        );

        $stmt->execute([
            $mess['id'],
            $mealDate,
            $data['meal_type'],
            $plannedCount,
            $actualCount,
            $u['id']
        ]);

        json_response(['ok' => true]);
    }
    if ($method === 'POST' && $path === '/ratings') {
        $u = auth_user(['student']);
        $mm = active_membership((int)$u['id']);

        if (!$mm) {
            json_response(['error' => 'Join a mess first'], 409);
        }

        require_fields($data, ['meal_date', 'meal_type', 'rating']);

        $stmt = db()->prepare(
            'INSERT INTO ratings
            (membership_id, meal_date, meal_type, rating, comment)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
            rating = VALUES(rating),
            comment = VALUES(comment)'
        );

        $stmt->execute([
            $mm['id'],
            $data['meal_date'],
            $data['meal_type'],
            (int)$data['rating'],
            $data['comment'] ?? null
        ]);

        json_response(['ok' => true]);
    }

    if ($method === 'POST' && $path === '/cleaning-duties') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);

        require_fields($data, [
            'duty_date',
            'duty_name',
            'membership_id'
        ]);

        $dutyDate = (string)$data['duty_date'];
        $dutyName = trim((string)$data['duty_name']);
        $membershipId = filter_var(
            $data['membership_id'],
            FILTER_VALIDATE_INT
        );

        $parsedDate = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $dutyDate
        );

        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $dutyDate) {
            json_response(['error' => 'Invalid duty date.'], 422);
        }

        if ($dutyName === '' || mb_strlen($dutyName) > 100) {
            json_response([
                'error' => 'Duty name must contain 1 to 100 characters.'
            ], 422);
        }

        if ($membershipId === false || $membershipId < 1) {
            json_response(['error' => 'Invalid student membership.'], 422);
        }

        // Confirm that the selected student is an active member
        // of this manager's own mess.
        $memberStmt = db()->prepare(
            'SELECT mm.id, mm.user_id
             FROM memberships mm
             WHERE mm.id = ?
               AND mm.mess_id = ?
               AND mm.status = "active"
             LIMIT 1'
        );

        $memberStmt->execute([
            $membershipId,
            $mess['id']
        ]);

        $member = $memberStmt->fetch();

        if (!$member) {
            json_response([
                'error' => 'Selected student is not an active member of your mess.'
            ], 404);
        }

        $stmt = db()->prepare(
            'INSERT INTO cleaning_duties
             (mess_id, duty_date, duty_name, membership_id, created_by)
             VALUES (?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $mess['id'],
            $dutyDate,
            $dutyName,
            $membershipId,
            $u['id']
        ]);

        $dutyId = (int)db()->lastInsertId();

        // Notify the assigned student.
        notify_user(
            (int)$member['user_id'],
            'New cleaning duty assigned',
            $dutyName . ' · ' . $dutyDate
        );

        json_response([
            'id' => $dutyId,
            'ok' => true
        ], 201);
    }

    if ($method === 'POST' && $path === '/issues') {
        $u=auth_user(['student']);$mm=active_membership((int)$u['id']);if(!$mm)json_response(['error'=>'Join a mess first'],409);require_fields($data,['topic','message']);$stmt=db()->prepare('INSERT INTO issues (mess_id,membership_id,topic,message) VALUES (?,?,?,?)');$stmt->execute([$mm['mess_id'],$mm['id'],$data['topic'],$data['message']]);json_response(['id'=>(int)db()->lastInsertId(),'status'=>'Open'],201);
    }
    if ($method === 'POST' && preg_match('#^/issues/(\d+)/reply$#',$path,$m)) {
        $u=auth_user(['manager']);require_fields($data,['reply']);$stmt=db()->prepare('SELECT i.id,i.membership_id,mm.user_id FROM issues i JOIN messes me ON me.id=i.mess_id JOIN memberships mm ON mm.id=i.membership_id WHERE i.id=? AND me.manager_id=?');$stmt->execute([(int)$m[1],$u['id']]);$issue=$stmt->fetch();if(!$issue)json_response(['error'=>'Issue not found'],404);db()->prepare('INSERT INTO issue_replies (issue_id,manager_id,reply) VALUES (?,?,?)')->execute([$issue['id'],$u['id'],$data['reply']]);db()->prepare('UPDATE issues SET status="Replied" WHERE id=?')->execute([$issue['id']]);notify_user((int)$issue['user_id'],'Manager replied to your report',$data['reply']);json_response(['ok'=>true]);
    }

    // Phase 2: gate events are written only by guards; manager corrections keep an audit trail.
    if ($method === 'POST' && $path === '/gate-events') {
        $u=auth_user(['guard']);require_fields($data,['membership_id','event_type']);if(!in_array($data['event_type'],['ENTRY','EXIT'],true))json_response(['error'=>'event_type must be ENTRY or EXIT'],422);
        $staff=db()->prepare('SELECT mess_id FROM mess_staff WHERE user_id=? AND staff_role="guard" LIMIT 1');$staff->execute([$u['id']]);$staffRow=$staff->fetch();if(!$staffRow)json_response(['error'=>'Guard is not assigned to a mess'],403);
        $stmt=db()->prepare('SELECT mm.mess_id FROM memberships mm WHERE mm.id=? AND mm.status="active" AND mm.mess_id=?');$stmt->execute([(int)$data['membership_id'],$staffRow['mess_id']]);$mm=$stmt->fetch();if(!$mm)json_response(['error'=>'Active member not found in your mess'],404);
        $stmt=db()->prepare('INSERT INTO entry_exit_records (mess_id,membership_id,event_type,recorded_by) VALUES (?,?,?,?)');$stmt->execute([$mm['mess_id'],(int)$data['membership_id'],$data['event_type'],$u['id']]);json_response(['id'=>(int)db()->lastInsertId(),'server_time'=>date(DATE_ATOM)],201);
    }
    if ($method === 'POST' && preg_match('#^/gate-events/(\d+)/correct$#',$path,$m)) {
        $u=auth_user(['manager']);require_fields($data,['event_type','reason']);$pdo=db();$stmt=$pdo->prepare('SELECT er.* FROM entry_exit_records er JOIN messes me ON me.id=er.mess_id WHERE er.id=? AND me.manager_id=?');$stmt->execute([(int)$m[1],$u['id']]);$old=$stmt->fetch();if(!$old)json_response(['error'=>'Record not found'],404);if(!in_array($data['event_type'],['ENTRY','EXIT'],true))json_response(['error'=>'Invalid event type'],422);
        $pdo->beginTransaction();$pdo->prepare('UPDATE entry_exit_records SET event_type=?,corrected_at=NOW() WHERE id=?')->execute([$data['event_type'],$old['id']]);$pdo->prepare('INSERT INTO audit_logs (actor_id,entity_type,entity_id,action,old_value,new_value,reason) VALUES (?,?,?,?,?,?,?)')->execute([$u['id'],'entry_exit_record',$old['id'],'correct',json_encode($old),json_encode(['event_type'=>$data['event_type']]),$data['reason']]);$pdo->commit();json_response(['ok'=>true]);
    }

    // Return complete database records for one selected month for manager CSV exports.
    if ($method === 'GET' && $path === '/reports/monthly') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);

        $month = trim((string)($_GET['month'] ?? ''));
        if (!preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            json_response(['error' => 'Invalid report month. Use YYYY-MM.'], 422);
        }

        $monthDate = DateTimeImmutable::createFromFormat('!Y-m', $month);
        if (!$monthDate || $monthDate->format('Y-m') !== $month) {
            json_response(['error' => 'Invalid report month. Use YYYY-MM.'], 422);
        }

        $startDate = $monthDate->format('Y-m-01');
        $endDate = $monthDate->modify('+1 month')->format('Y-m-01');
        $pdo = db();
        $messId = (int)$mess['id'];

        $stmt = $pdo->prepare(
            'SELECT mm.id, mm.monthly_rent, mm.status, mm.room_label,
                    mm.joined_at, mm.left_at, u.full_name, u.login_id
             FROM memberships mm
             JOIN users u ON u.id = mm.user_id
             WHERE mm.mess_id = ?
             ORDER BY u.full_name'
        );
        $stmt->execute([$messId]);
        $members = $stmt->fetchAll();

        $stmt = $pdo->prepare(
            'SELECT rp.*, u.full_name, u.login_id,
                    mm.monthly_rent, mm.status AS membership_status
             FROM rent_payments rp
             JOIN memberships mm ON mm.id = rp.membership_id
             JOIN users u ON u.id = mm.user_id
             WHERE mm.mess_id = ? AND rp.bill_month = ?
             ORDER BY u.full_name, rp.created_at'
        );
        $stmt->execute([$messId, $month]);
        $rentPayments = $stmt->fetchAll();

        $stmt = $pdo->prepare(
            'SELECT e.id, e.expense_type, e.amount, e.bill_month, e.created_at,
                    COUNT(es.id) AS member_count,
                    COALESCE(SUM(es.share_amount), 0) AS allocated_total
             FROM expenses e
             LEFT JOIN expense_shares es ON es.expense_id = e.id
             WHERE e.mess_id = ? AND e.bill_month = ?
             GROUP BY e.id, e.expense_type, e.amount, e.bill_month, e.created_at
             ORDER BY e.id'
        );
        $stmt->execute([$messId, $month]);
        $expenses = $stmt->fetchAll();

        $stmt = $pdo->prepare(
            'SELECT ep.*, u.full_name, u.login_id
             FROM expense_payments ep
             JOIN memberships mm ON mm.id = ep.membership_id
             JOIN users u ON u.id = mm.user_id
             WHERE mm.mess_id = ? AND ep.bill_month = ?
             ORDER BY u.full_name, ep.created_at'
        );
        $stmt->execute([$messId, $month]);
        $expensePayments = $stmt->fetchAll();

        $stmt = $pdo->prepare(
            'SELECT mp.*, u.full_name, u.login_id
             FROM meal_plans mp
             JOIN memberships mm ON mm.id = mp.membership_id
             JOIN users u ON u.id = mm.user_id
             WHERE mm.mess_id = ?
               AND mp.plan_date >= ? AND mp.plan_date < ?
             ORDER BY mp.plan_date, u.full_name'
        );
        $stmt->execute([$messId, $startDate, $endDate]);
        $mealPlans = $stmt->fetchAll();

        $stmt = $pdo->prepare(
            'SELECT *
             FROM predictions
             WHERE mess_id = ?
               AND target_date >= ? AND target_date < ?
             ORDER BY target_date, meal_type'
        );
        $stmt->execute([$messId, $startDate, $endDate]);
        $predictions = $stmt->fetchAll();

        $stmt = $pdo->prepare(
            'SELECT *
             FROM meal_records
             WHERE mess_id = ?
               AND meal_date >= ? AND meal_date < ?
             ORDER BY meal_date, meal_type'
        );
        $stmt->execute([$messId, $startDate, $endDate]);
        $mealRecords = $stmt->fetchAll();

        $stmt = $pdo->prepare(
            'SELECT er.*, u.full_name AS student_name,
                    gu.full_name AS guard_name
             FROM entry_exit_records er
             JOIN memberships mm ON mm.id = er.membership_id
             JOIN users u ON u.id = mm.user_id
             JOIN users gu ON gu.id = er.recorded_by
             WHERE er.mess_id = ?
               AND er.occurred_at >= ? AND er.occurred_at < ?
             ORDER BY er.occurred_at'
        );
        $stmt->execute([$messId, $startDate, $endDate]);
        $gateEvents = $stmt->fetchAll();

        $stmt = $pdo->prepare(
            'SELECT al.id, al.entity_id AS record_id, al.old_value, al.new_value,
                    al.reason, al.created_at,
                    actor.full_name AS actor_name,
                    student.full_name AS student_name
             FROM audit_logs al
             JOIN entry_exit_records er ON er.id = al.entity_id
             JOIN users actor ON actor.id = al.actor_id
             JOIN memberships mm ON mm.id = er.membership_id
             JOIN users student ON student.id = mm.user_id
             WHERE er.mess_id = ?
               AND al.entity_type = "entry_exit_record"
               AND al.action = "correct"
               AND al.created_at >= ? AND al.created_at < ?
             ORDER BY al.created_at'
        );
        $stmt->execute([$messId, $startDate, $endDate]);
        $gateAuditLogs = $stmt->fetchAll();

        json_response([
            'month' => $month,
            'members' => $members,
            'rent_payments' => $rentPayments,
            'expenses' => $expenses,
            'expense_payments' => $expensePayments,
            'meal_plans' => $mealPlans,
            'predictions' => $predictions,
            'meal_records' => $mealRecords,
            'gate_events' => $gateEvents,
            'gate_audit_logs' => $gateAuditLogs
        ]);
    }

    if ($method === 'GET' && $path === '/reports') {
        $u = auth_user(['manager']);
        $mess = manager_mess((int)$u['id']);

        // Monthly expense report
        $stmt = db()->prepare(
            'SELECT bill_month, SUM(amount) AS total
            FROM expenses
            WHERE mess_id = ?
            GROUP BY bill_month
            ORDER BY bill_month DESC'
        );

        $stmt->execute([$mess['id']]);
        $expenses = $stmt->fetchAll();

        // Student meal ratings and comments
        $ratingStmt = db()->prepare(
            'SELECT
                r.id,
                r.meal_date,
                r.meal_type,
                r.rating,
                r.comment,
                r.created_at,
                u.full_name AS student_name
            FROM ratings r
            JOIN memberships mm ON mm.id = r.membership_id
            JOIN users u ON u.id = mm.user_id
            WHERE mm.mess_id = ?
            ORDER BY r.meal_date DESC, r.created_at DESC'
        );

        $ratingStmt->execute([$mess['id']]);
        $ratings = $ratingStmt->fetchAll();

        json_response([
            'expenses' => $expenses,
            'ratings' => $ratings
        ]);
    }

    json_response(['error'=>'Route not found','method'=>$method,'path'=>$path],404);
} catch (PDOException $e) {
    if (getenv('APP_DEBUG') === 'true') json_response(['error'=>'Database error','detail'=>$e->getMessage()],500);
    json_response(['error'=>'Database error'],500);
} catch (Throwable $e) {
    if (getenv('APP_DEBUG') === 'true') json_response(['error'=>'Server error','detail'=>$e->getMessage()],500);
    json_response(['error'=>'Server error'],500);
}
