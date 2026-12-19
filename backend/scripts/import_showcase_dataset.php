<?php
declare(strict_types=1);

/**
 * SmartMess AI showcase data importer.
 * CLI only. Dry-run is the default. It performs no schema changes.
 * Dataset timestamps use Asia/Dhaka and are converted to UTC to match bootstrap.php.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
$opts = ['mode'=>'dry-run','file'=>null,'manager-login'=>null,'validate-only'=>false];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--import') $opts['mode']='import';
    elseif ($arg === '--dry-run') $opts['mode']='dry-run';
    elseif ($arg === '--validate-only') $opts['validate-only']=true;
    elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage:\nphp backend/scripts/import_showcase_dataset.php --file=/path/to/dataset.json [--validate-only] [--manager-login=LOGIN] [--dry-run|--import]\n\n";
        echo "--validate-only checks JSON locally. --dry-run is the default and writes nothing.\n";
        echo "--import requires typing IMPORT SHOWCASE DATA.\n";
        exit(0);
    } elseif (str_starts_with($arg, '--file=')) $opts['file']=substr($arg,7);
    elseif (str_starts_with($arg, '--manager-login=')) $opts['manager-login']=substr($arg,16);
    else { fwrite(STDERR,"Unknown argument: {$arg}\n"); exit(2); }
}
function ask(string $label,string $default=''): string {
    fwrite(STDOUT,$label.($default!==''?" [{$default}]":'').': ');
    $v=trim((string)fgets(STDIN));
    return $v!==''?$v:$default;
}
function askSecret(string $label): string {
    fwrite(STDOUT,$label.': ');
    if (function_exists('shell_exec')) @shell_exec('stty -echo 2>/dev/null');
    $v=rtrim((string)fgets(STDIN),"\r\n");
    if (function_exists('shell_exec')) { @shell_exec('stty echo 2>/dev/null'); fwrite(STDOUT,"\n"); }
    return $v;
}
function arrField(array $d,string $k): array {
    if (!isset($d[$k]) || !is_array($d[$k])) throw new RuntimeException("Dataset field '{$k}' must be an array or object.");
    return $d[$k];
}
function uniqueRefs(array $rows,string $name): array {
    $out=[];
    foreach ($rows as $i=>$r) {
        if (!is_array($r) || empty($r['ref']) || isset($out[$r['ref']])) throw new RuntimeException("Missing or duplicate ref in {$name} row {$i}.");
        $out[$r['ref']]=true;
    }
    return $out;
}
function refCheck(?string $ref,array $allowed,string $where): void {
    if ($ref!==null && !isset($allowed[$ref])) throw new RuntimeException("Unknown reference '{$ref}' at {$where}.");
}
function validateData(array $d): array {
    $meta=arrField($d,'metadata'); $mess=arrField($d,'mess'); $guard=arrField($d,'guard');
    if (($meta['synthetic_data']??false)!==true) throw new RuntimeException('Dataset is not marked synthetic.');
    if (($meta['period_start']??'')!=='2026-09-01' || ($meta['period_end']??'')!=='2026-12-18') throw new RuntimeException('Unexpected dataset date range.');
    if (($mess['mess_code']??'')!=='SM-SHOW-2026' || (int)($mess['capacity']??0)<35) throw new RuntimeException('Unexpected showcase mess code or capacity.');
    if (($guard['ref']??'')!=='showcase_guard' || ($guard['role']??'')!=='guard') throw new RuntimeException('Unexpected guard definition.');
    $keys=['staff','meal_prices','floors','blocks','students','weekly_menu_templates','menus','meal_plans','meal_wallets','meal_wallet_topup_requests','meal_wallet_transactions','meal_reservations','meal_serving_confirmations','meal_records','ratings','rent_payments','expenses','cleaning_duties','entry_exit_records','issues','issue_replies','notifications','meal_food_expenses','audit_logs'];
    foreach ($keys as $k) arrField($d,$k);
    if (count($d['students'])!==35) throw new RuntimeException('Expected exactly 35 synthetic student accounts.');
    $students=[]; $members=[];
    foreach ($d['students'] as $i=>$s) {
        if (!is_array($s)||empty($s['ref'])||empty($s['membership']['ref'])||($s['role']??'')!=='student') throw new RuntimeException("Invalid student row {$i}.");
        if (isset($students[$s['ref']])||isset($members[$s['membership']['ref']])) throw new RuntimeException('Duplicate student or membership ref.');
        $students[$s['ref']]=true; $members[$s['membership']['ref']]=true;
    }
    $floors=uniqueRefs($d['floors'],'floors'); $blocks=uniqueRefs($d['blocks'],'blocks');
    $wallets=uniqueRefs($d['meal_wallets'],'wallets'); uniqueRefs($d['menus'],'menus'); $issues=uniqueRefs($d['issues'],'issues');
    $gates=[];
    foreach ($d['entry_exit_records'] as $i=>$r) {
        if (empty($r['ref'])||isset($gates[$r['ref']])) throw new RuntimeException("Duplicate or missing gate ref at row {$i}.");
        $gates[$r['ref']]=true;
    }
    $users=$students+['showcase_guard'=>true,'existing_manager'=>true];
    refCheck($mess['manager_ref']??null,['existing_manager'=>true],'mess.manager_ref');
    foreach ($d['blocks'] as $r) refCheck($r['floor_ref']??null,$floors,'block.floor');
    foreach ($d['students'] as $s) {
        refCheck($s['membership']['floor_ref']??null,$floors,'student.floor');
        refCheck($s['membership']['block_ref']??null,$blocks,'student.block');
    }
    foreach ($d['staff'] as $r) {
        refCheck($r['user_ref']??null,['showcase_guard'=>true]+$students,'staff.user');
        refCheck($r['created_by_ref']??null,['existing_manager'=>true],'staff.creator');
    }
    foreach (['meal_prices'=>'updated_by_ref','weekly_menu_templates'=>'updated_by_ref','menus'=>'updated_by_ref','meal_serving_confirmations'=>'confirmed_by_ref','meal_records'=>'recorded_by_ref','rent_payments'=>'reviewed_by_ref','expenses'=>'created_by_ref','cleaning_duties'=>'created_by_ref','meal_food_expenses'=>'created_by_ref'] as $k=>$field) {
        foreach ($d[$k] as $r) if (isset($r[$field])) refCheck($r[$field],['existing_manager'=>true],"{$k}.{$field}");
    }
    foreach ($d['meal_plans'] as $r) refCheck($r['membership_ref']??null,$members,'meal plan member');
    foreach ($d['meal_wallets'] as $r) refCheck($r['membership_ref']??null,$members,'wallet member');
    foreach ($d['meal_wallet_topup_requests'] as $r) {
        refCheck($r['membership_ref']??null,$members,'topup member'); refCheck($r['wallet_ref']??null,$wallets,'topup wallet');
        refCheck($r['reviewed_by_ref']??null,['existing_manager'=>true],'topup reviewer');
    }
    foreach ($d['meal_wallet_transactions'] as $r) {
        refCheck($r['wallet_ref']??null,$wallets,'wallet transaction wallet');
        refCheck($r['created_by_ref']??null,$users,'wallet transaction creator');
    }
    foreach ($d['meal_reservations'] as $r) {
        refCheck($r['membership_ref']??null,$members,'reservation member'); refCheck($r['wallet_ref']??null,$wallets,'reservation wallet');
    }
    foreach ($d['ratings'] as $r) refCheck($r['membership_ref']??null,$members,'rating member');
    foreach ($d['rent_payments'] as $r) refCheck($r['membership_ref']??null,$members,'rent member');
    foreach ($d['expenses'] as $r) {
        refCheck($r['floor_ref']??null,$floors,'expense floor'); refCheck($r['block_ref']??null,$blocks,'expense block');
        foreach ($r['shares']??[] as $share) refCheck($share['membership_ref']??null,$members,'expense share member');
    }
    foreach ($d['cleaning_duties'] as $r) {
        refCheck($r['membership_ref']??null,$members,'cleaning member'); refCheck($r['floor_ref']??null,$floors,'cleaning floor');
        refCheck($r['block_ref']??null,$blocks,'cleaning block');
    }
    foreach ($d['entry_exit_records'] as $r) {
        refCheck($r['membership_ref']??null,$members,'gate member'); refCheck($r['recorded_by_ref']??null,['showcase_guard'=>true],'gate guard');
    }
    foreach ($d['issues'] as $r) refCheck($r['membership_ref']??null,$members,'issue member');
    foreach ($d['issue_replies'] as $r) {
        refCheck($r['issue_ref']??null,$issues,'reply issue'); refCheck($r['manager_ref']??null,['existing_manager'=>true],'reply manager');
    }
    foreach ($d['notifications'] as $r) refCheck($r['user_ref']??null,$students,'notification user');
    foreach ($d['audit_logs'] as $r) {
        refCheck($r['actor_ref']??null,['existing_manager'=>true],'audit actor'); refCheck($r['entity_ref']??null,$gates,'audit gate event');
    }
    $ids=[$guard['login_id']??'']; $emails=[$guard['email']??''];
    foreach ($d['students'] as $s) { $ids[]=(string)($s['login_id']??''); $emails[]=(string)($s['email']??''); }
    if (in_array('', $ids,true)||count($ids)!==count(array_unique($ids))) throw new RuntimeException('Missing or duplicate demo Login IDs.');
    if (in_array('', $emails,true)||count($emails)!==count(array_unique($emails))) throw new RuntimeException('Missing or duplicate demo emails.');
    foreach ($emails as $e) if (!str_ends_with(strtolower($e),'@example.test')) throw new RuntimeException('Synthetic account emails must use example.test.');
    $last=[]; $tx=$d['meal_wallet_transactions'];
    usort($tx,static fn(array $a,array $b):int=>[$a['created_at'],$a['ref']]<=>[$b['created_at'],$b['ref']]);
    foreach ($tx as $r) $last[$r['wallet_ref']]=$r;
    foreach ($d['meal_wallets'] as $w) {
        $t=$last[$w['ref']]??null;
        if ($t && (round((float)$t['balance_after'],2)!==round((float)$w['balance'],2)||round((float)$t['reserved_balance_after'],2)!==round((float)$w['reserved_balance'],2))) throw new RuntimeException("Wallet ledger mismatch: {$w['ref']}.");
    }
    foreach ($d['expenses'] as $e) {
        $sum=round(array_sum(array_map(static fn(array $s):float=>(float)$s['share_amount'],$e['shares']??[])),2);
        if ($sum!==round((float)$e['amount'],2)) throw new RuntimeException("Expense shares mismatch: {$e['ref']}.");
    }
    $counts=[];
    foreach (['students','menus','meal_plans','meal_wallet_transactions','meal_reservations','ratings','rent_payments','expenses','cleaning_duties','entry_exit_records','issues','meal_food_expenses'] as $k) $counts[$k]=count($d[$k]);
    return ['counts'=>$counts];
}
function utcTime(?string $v): ?string {
    if ($v===null||$v==='') return null;
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$v,new DateTimeZone('Asia/Dhaka'));
    $err=DateTimeImmutable::getLastErrors();
    if (!$dt||($err!==false&&($err['warning_count']||$err['error_count']))) throw new RuntimeException("Invalid Dhaka timestamp: {$v}");
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function one(PDO $pdo,string $table,array $row): int {
    $cols=implode(', ',array_keys($row)); $marks=implode(', ',array_fill(0,count($row),'?'));
    $pdo->prepare("INSERT INTO {$table} ({$cols}) VALUES ({$marks})")->execute(array_values($row));
    return (int)$pdo->lastInsertId();
}
function many(PDO $pdo,string $table,array $cols,array $rows,int $chunk=100): void {
    if (!$rows) return;
    $colSql=implode(', ',$cols); $tuple='('.implode(', ',array_fill(0,count($cols),'?')).')';
    foreach (array_chunk($rows,$chunk) as $batch) {
        $values=[]; foreach ($batch as $row) {
            if (count($row)!==count($cols)) throw new RuntimeException("Invalid row width: {$table}.");
            array_push($values,...$row);
        }
        $sql="INSERT INTO {$table} ({$colSql}) VALUES ".implode(', ',array_fill(0,count($batch),$tuple));
        $pdo->prepare($sql)->execute($values);
    }
}
function schemaPreflight(PDO $pdo): void {
    $required=[
        'users'=>['id','role','full_name','login_id','email','email_verified_at','phone','phone_verified_at','password_hash','created_at'],
        'messes'=>['id','manager_id','name','mess_code','address','capacity','created_at'],
        'mess_floors'=>['id','mess_id','name'],'mess_blocks'=>['id','mess_id','floor_id','name'],
        'memberships'=>['id','mess_id','user_id','room_label','block_id','floor_id','monthly_rent','status','joined_at','created_at'],
        'mess_staff'=>['id','mess_id','user_id','staff_role','staff_code','created_by'],
        'mess_meal_prices'=>['id','mess_id','meal_type','price','updated_by'],
        'weekly_menu_templates'=>['id','mess_id','weekday','breakfast','lunch','dinner','updated_by'],
        'menus'=>['id','mess_id','menu_date','breakfast','lunch','dinner','updated_by','updated_at'],
        'meal_plans'=>['id','membership_id','plan_date','breakfast','lunch','dinner','updated_at'],
        'meal_wallets'=>['id','membership_id','balance','reserved_balance','created_at'],
        'meal_wallet_topup_requests'=>['id','mess_id','membership_id','wallet_id','amount','payment_method','transaction_id','student_note','status','review_note','reviewed_by','reviewed_at','created_at'],
        'meal_wallet_transactions'=>['id','wallet_id','transaction_type','amount','balance_after','reserved_balance_after','note','created_by','created_at'],
        'meal_reservations'=>['id','mess_id','membership_id','wallet_id','meal_date','meal_type','price','status','served_at','finalized_at','created_at','updated_at'],
        'meal_serving_confirmations'=>['id','mess_id','meal_date','meal_type','served_count','confirmed_by','confirmed_at'],
        'meal_records'=>['id','mess_id','meal_date','meal_type','planned_count','actual_count','recorded_by','created_at'],
        'ratings'=>['id','membership_id','meal_date','meal_type','rating','comment','created_at'],
        'rent_payments'=>['id','membership_id','bill_month','amount','method','transaction_id','status','reviewed_by','reviewed_at','created_at'],
        'expenses'=>['id','mess_id','expense_type','amount','bill_month','created_by','scope_type','block_id','floor_id','scope_label_snapshot','created_at'],
        'expense_shares'=>['id','expense_id','membership_id','share_amount'],
        'cleaning_duties'=>['id','mess_id','duty_date','duty_name','membership_id','created_by','scope_type','block_id','floor_id','scope_label_snapshot','completed_at','created_at'],
        'entry_exit_records'=>['id','mess_id','membership_id','event_type','recorded_by','occurred_at','corrected_at'],
        'issues'=>['id','mess_id','membership_id','topic','message','status','created_at'],
        'issue_replies'=>['id','issue_id','manager_id','reply','created_at'],
        'notifications'=>['id','user_id','mess_id','title','body','read_at','created_at'],
        'meal_food_expenses'=>['id','mess_id','purchase_date','merchant','amount','items_text','ocr_text','receipt_filename','created_by','created_at'],
        'audit_logs'=>['id','actor_id','entity_type','entity_id','action','old_value','new_value','reason','created_at']
    ];
    $q=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $c=$pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    foreach ($required as $table=>$cols) {
        $q->execute([$table]); $engine=$q->fetchColumn();
        if (!$engine) throw new RuntimeException("Required table missing: {$table}.");
        if (strtoupper((string)$engine)!=='INNODB') throw new RuntimeException("Table {$table} is not InnoDB; cannot guarantee rollback.");
        $c->execute([$table]); $present=array_fill_keys($c->fetchAll(PDO::FETCH_COLUMN),true);
        $missing=array_values(array_filter($cols,static fn(string $col):bool=>!isset($present[$col])));
        if ($missing) throw new RuntimeException("Table {$table} is missing columns: ".implode(', ',$missing));
    }
}
function dbPreflight(PDO $pdo,string $managerLogin,array $d): int {
    $q=$pdo->prepare('SELECT id,role FROM users WHERE login_id=? LIMIT 1'); $q->execute([$managerLogin]); $m=$q->fetch(PDO::FETCH_ASSOC);
    if (!$m||$m['role']!=='manager') throw new RuntimeException("Manager Login ID '{$managerLogin}' was not found or is not a manager.");
    $q=$pdo->prepare('SELECT id FROM messes WHERE mess_code=? LIMIT 1'); $q->execute([$d['mess']['mess_code']]);
    if ($q->fetchColumn()) throw new RuntimeException('Showcase mess code already exists; duplicate import blocked.');
    $l=$pdo->prepare('SELECT id FROM users WHERE login_id=? LIMIT 1'); $e=$pdo->prepare('SELECT id FROM users WHERE email=? LIMIT 1');
    foreach (array_merge([$d['guard']],$d['students']) as $u) {
        $l->execute([$u['login_id']]); if ($l->fetchColumn()) throw new RuntimeException("Login ID already exists: {$u['login_id']}.");
        $e->execute([$u['email']]); if ($e->fetchColumn()) throw new RuntimeException("Email already exists: {$u['email']}.");
    }
    return (int)$m['id'];
}
function summary(array $s,string $mode,string $db): void {
    echo "\nSmartMess showcase preflight\nMode: {$mode}\nDatabase: {$db}\nMess: SmartMess Showcase Mess (SM-SHOW-2026)\nPeriod: 2026-09-01 to 2026-12-18\nSynthetic data only.\n\n";
    foreach ($s['counts'] as $k=>$v) echo str_pad($k,30).$v."\n";
}

function importShowcase(PDO $pdo,array $d,int $managerId,string $folder): void {
    $password=bin2hex(random_bytes(12)).'Aa1!';
    $hash=password_hash($password,PASSWORD_DEFAULT);
    if ($hash===false) throw new RuntimeException('Could not hash generated demo password.');
    $credentialFile=$folder.DIRECTORY_SEPARATOR.'smartmess-showcase-credentials.txt';
    if (file_exists($credentialFile)) throw new RuntimeException("Credentials file already exists: {$credentialFile}.");
    $users=['existing_manager'=>$managerId]; $members=$floors=$blocks=$wallets=$issues=$gateIds=[];
    $auditRefs=[]; foreach ($d['audit_logs'] as $a) $auditRefs[$a['entity_ref']]=true;
    $pdo->beginTransaction();
    try {
        $m=$d['mess'];
        $messId=one($pdo,'messes',['manager_id'=>$managerId,'name'=>$m['name'],'mess_code'=>$m['mess_code'],'address'=>$m['address'],'capacity'=>(int)$m['capacity'],'created_at'=>utcTime($m['created_at'])]);
        foreach ($d['floors'] as $r) $floors[$r['ref']]=one($pdo,'mess_floors',['mess_id'=>$messId,'name'=>$r['name']]);
        foreach ($d['blocks'] as $r) $blocks[$r['ref']]=one($pdo,'mess_blocks',['mess_id'=>$messId,'floor_id'=>$floors[$r['floor_ref']],'name'=>$r['name']]);
        $g=$d['guard'];
        $users[$g['ref']]=one($pdo,'users',['role'=>'guard','full_name'=>$g['full_name'],'login_id'=>$g['login_id'],'email'=>$g['email'],'email_verified_at'=>null,'phone'=>null,'phone_verified_at'=>null,'password_hash'=>$hash,'created_at'=>utcTime($g['created_at'])]);
        foreach ($d['students'] as $s) $users[$s['ref']]=one($pdo,'users',['role'=>'student','full_name'=>$s['full_name'],'login_id'=>$s['login_id'],'email'=>$s['email'],'email_verified_at'=>null,'phone'=>null,'phone_verified_at'=>null,'password_hash'=>$hash,'created_at'=>utcTime($s['created_at'])]);
        foreach ($d['students'] as $s) {
            $x=$s['membership'];
            $members[$x['ref']]=one($pdo,'memberships',['mess_id'=>$messId,'user_id'=>$users[$s['ref']],'room_label'=>$x['room_label'],'block_id'=>isset($x['block_ref'])?$blocks[$x['block_ref']]:null,'floor_id'=>isset($x['floor_ref'])?$floors[$x['floor_ref']]:null,'monthly_rent'=>$x['monthly_rent'],'status'=>$x['status'],'joined_at'=>utcTime($x['joined_at']??null),'created_at'=>utcTime($x['joined_at']??null)]);
        }
        foreach ($d['staff'] as $r) one($pdo,'mess_staff',['mess_id'=>$messId,'user_id'=>$users[$r['user_ref']],'staff_role'=>$r['staff_role'],'staff_code'=>$r['staff_code'],'created_by'=>$users[$r['created_by_ref']]]);
        $rows=[]; foreach ($d['meal_prices'] as $r) $rows[]=[$messId,$r['meal_type'],$r['price'],$users[$r['updated_by_ref']]];
        many($pdo,'mess_meal_prices',['mess_id','meal_type','price','updated_by'],$rows);
        $rows=[]; foreach ($d['weekly_menu_templates'] as $r) $rows[]=[$messId,(int)$r['weekday'],$r['breakfast'],$r['lunch'],$r['dinner'],$users[$r['updated_by_ref']]];
        many($pdo,'weekly_menu_templates',['mess_id','weekday','breakfast','lunch','dinner','updated_by'],$rows);
        $rows=[]; foreach ($d['menus'] as $r) $rows[]=[$messId,$r['menu_date'],$r['breakfast'],$r['lunch'],$r['dinner'],$users[$r['updated_by_ref']],utcTime($r['updated_at']??null)];
        many($pdo,'menus',['mess_id','menu_date','breakfast','lunch','dinner','updated_by','updated_at'],$rows);
        $firstTopup=[]; foreach ($d['meal_wallet_topup_requests'] as $r) if (!isset($firstTopup[$r['membership_ref']])||$r['created_at']<$firstTopup[$r['membership_ref']]) $firstTopup[$r['membership_ref']]=$r['created_at'];
        foreach ($d['meal_wallets'] as $r) $wallets[$r['ref']]=one($pdo,'meal_wallets',['membership_id'=>$members[$r['membership_ref']],'balance'=>$r['balance'],'reserved_balance'=>$r['reserved_balance'],'created_at'=>utcTime($firstTopup[$r['membership_ref']]??'2026-08-31 00:00:00')]);
        $rows=[]; foreach ($d['meal_wallet_topup_requests'] as $r) $rows[]=[$messId,$members[$r['membership_ref']],$wallets[$r['wallet_ref']],$r['amount'],$r['payment_method'],$r['transaction_id'],$r['student_note'],$r['status'],$r['review_note'],$users[$r['reviewed_by_ref']],utcTime($r['reviewed_at']??null),utcTime($r['created_at'])];
        many($pdo,'meal_wallet_topup_requests',['mess_id','membership_id','wallet_id','amount','payment_method','transaction_id','student_note','status','review_note','reviewed_by','reviewed_at','created_at'],$rows);
        $tx=$d['meal_wallet_transactions']; usort($tx,static fn(array $a,array $b):int=>[$a['created_at'],$a['ref']]<=>[$b['created_at'],$b['ref']]);
        $rows=[]; foreach ($tx as $r) $rows[]=[$wallets[$r['wallet_ref']],$r['transaction_type'],$r['amount'],$r['balance_after'],$r['reserved_balance_after'],$r['note'],$users[$r['created_by_ref']],utcTime($r['created_at'])];
        many($pdo,'meal_wallet_transactions',['wallet_id','transaction_type','amount','balance_after','reserved_balance_after','note','created_by','created_at'],$rows,100);
        $planTimes=[]; $rows=[]; foreach ($d['meal_plans'] as $r) {
            $planTimes[$r['membership_ref'].'|'.$r['plan_date']]=$r['updated_at']??($r['plan_date'].' 20:00:00');
            $rows[]=[$members[$r['membership_ref']],$r['plan_date'],(int)$r['breakfast'],(int)$r['lunch'],(int)$r['dinner'],utcTime($r['updated_at']??null)];
        }
        many($pdo,'meal_plans',['membership_id','plan_date','breakfast','lunch','dinner','updated_at'],$rows,120);
        $rows=[]; foreach ($d['meal_reservations'] as $r) {
            $created=$planTimes[$r['membership_ref'].'|'.$r['meal_date']]??($r['meal_date'].' 20:00:00');
            $rows[]=[$messId,$members[$r['membership_ref']],$wallets[$r['wallet_ref']],$r['meal_date'],$r['meal_type'],$r['price'],$r['status'],utcTime($r['served_at']??null),utcTime($r['finalized_at']??null),utcTime($created),utcTime($created)];
        }
        many($pdo,'meal_reservations',['mess_id','membership_id','wallet_id','meal_date','meal_type','price','status','served_at','finalized_at','created_at','updated_at'],$rows,100);
        $rows=[]; foreach ($d['meal_serving_confirmations'] as $r) $rows[]=[$messId,$r['meal_date'],$r['meal_type'],(int)$r['served_count'],$users[$r['confirmed_by_ref']],utcTime($r['confirmed_at'])];
        many($pdo,'meal_serving_confirmations',['mess_id','meal_date','meal_type','served_count','confirmed_by','confirmed_at'],$rows);
        $rows=[]; foreach ($d['meal_records'] as $r) $rows[]=[$messId,$r['meal_date'],$r['meal_type'],(int)$r['planned_count'],$r['actual_count'],$users[$r['recorded_by_ref']],utcTime($r['created_at'])];
        many($pdo,'meal_records',['mess_id','meal_date','meal_type','planned_count','actual_count','recorded_by','created_at'],$rows);
        $rows=[]; foreach ($d['ratings'] as $r) $rows[]=[$members[$r['membership_ref']],$r['meal_date'],$r['meal_type'],(int)$r['rating'],$r['comment'],utcTime($r['created_at'])];
        many($pdo,'ratings',['membership_id','meal_date','meal_type','rating','comment','created_at'],$rows);
        $rows=[]; foreach ($d['rent_payments'] as $r) $rows[]=[$members[$r['membership_ref']],$r['bill_month'],$r['amount'],$r['method'],$r['transaction_id'],$r['status'],isset($r['reviewed_by_ref'])?$users[$r['reviewed_by_ref']]:null,utcTime($r['reviewed_at']??null),utcTime($r['created_at'])];
        many($pdo,'rent_payments',['membership_id','bill_month','amount','method','transaction_id','status','reviewed_by','reviewed_at','created_at'],$rows);
        $expenseIds=[]; foreach ($d['expenses'] as $r) $expenseIds[$r['ref']]=one($pdo,'expenses',['mess_id'=>$messId,'expense_type'=>$r['expense_type'],'amount'=>$r['amount'],'bill_month'=>$r['bill_month'],'created_by'=>$users[$r['created_by_ref']],'scope_type'=>$r['scope_type'],'block_id'=>isset($r['block_ref'])?$blocks[$r['block_ref']]:null,'floor_id'=>isset($r['floor_ref'])?$floors[$r['floor_ref']]:null,'scope_label_snapshot'=>$r['scope_label_snapshot'],'created_at'=>utcTime($r['created_at'])]);
        $rows=[]; foreach ($d['expenses'] as $e) foreach ($e['shares'] as $s) $rows[]=[$expenseIds[$e['ref']],$members[$s['membership_ref']],$s['share_amount']];
        many($pdo,'expense_shares',['expense_id','membership_id','share_amount'],$rows);
        $rows=[]; foreach ($d['cleaning_duties'] as $r) $rows[]=[$messId,$r['duty_date'],$r['duty_name'],isset($r['membership_ref'])?$members[$r['membership_ref']]:null,$users[$r['created_by_ref']],$r['scope_type'],isset($r['block_ref'])?$blocks[$r['block_ref']]:null,isset($r['floor_ref'])?$floors[$r['floor_ref']]:null,$r['scope_label_snapshot'],utcTime($r['completed_at']??null),utcTime($r['created_at'])];
        many($pdo,'cleaning_duties',['mess_id','duty_date','duty_name','membership_id','created_by','scope_type','block_id','floor_id','scope_label_snapshot','completed_at','created_at'],$rows);
        $gateRows=[]; foreach ($d['entry_exit_records'] as $r) {
            $v=[$messId,$members[$r['membership_ref']],$r['event_type'],$users[$r['recorded_by_ref']],utcTime($r['occurred_at']),utcTime($r['corrected_at']??null)];
            if (isset($auditRefs[$r['ref']])) $gateIds[$r['ref']]=one($pdo,'entry_exit_records',['mess_id'=>$v[0],'membership_id'=>$v[1],'event_type'=>$v[2],'recorded_by'=>$v[3],'occurred_at'=>$v[4],'corrected_at'=>$v[5]]);
            else $gateRows[]=$v;
        }
        many($pdo,'entry_exit_records',['mess_id','membership_id','event_type','recorded_by','occurred_at','corrected_at'],$gateRows,120);
        foreach ($d['issues'] as $r) $issues[$r['ref']]=one($pdo,'issues',['mess_id'=>$messId,'membership_id'=>$members[$r['membership_ref']],'topic'=>$r['topic'],'message'=>$r['message'],'status'=>$r['status'],'created_at'=>utcTime($r['created_at'])]);
        $rows=[]; foreach ($d['issue_replies'] as $r) $rows[]=[$issues[$r['issue_ref']],$users[$r['manager_ref']],$r['reply'],utcTime($r['created_at'])];
        many($pdo,'issue_replies',['issue_id','manager_id','reply','created_at'],$rows);
        $rows=[]; foreach ($d['notifications'] as $r) $rows[]=[$users[$r['user_ref']],$messId,$r['title'],$r['body'],utcTime($r['read_at']??null),utcTime($r['created_at'])];
        many($pdo,'notifications',['user_id','mess_id','title','body','read_at','created_at'],$rows);
        $rows=[]; foreach ($d['meal_food_expenses'] as $r) $rows[]=[$messId,$r['purchase_date'],$r['merchant'],$r['amount'],$r['items_text'],$r['ocr_text'],$r['receipt_filename'],$users[$r['created_by_ref']],utcTime($r['created_at'])];
        many($pdo,'meal_food_expenses',['mess_id','purchase_date','merchant','amount','items_text','ocr_text','receipt_filename','created_by','created_at'],$rows);
        $rows=[]; foreach ($d['audit_logs'] as $r) $rows[]=[$users[$r['actor_ref']],$r['entity_type'],$gateIds[$r['entity_ref']],$r['action'],json_encode($r['old_value']??null,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),json_encode($r['new_value']??null,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$r['reason'],utcTime($r['created_at'])];
        many($pdo,'audit_logs',['actor_id','entity_type','entity_id','action','old_value','new_value','reason','created_at'],$rows);

        $g=$d['guard']; $credentialFile=$folder.DIRECTORY_SEPARATOR.'smartmess-showcase-credentials.txt';
        if (file_exists($credentialFile)) throw new RuntimeException("Credentials file already exists: {$credentialFile}");
        $text="SmartMess AI Showcase demo accounts\nSynthetic accounts only. Use Login ID, not email.\nShared temporary demo password: {$password}\n\nGuard: {$g['login_id']}\n";
        foreach ($d['students'] as $s) $text.="Student: {$s['login_id']} | {$s['full_name']}\n";
        $fh=fopen($credentialFile,'x'); if (!$fh) throw new RuntimeException('Could not create local credentials file.');
        fwrite($fh,$text); fclose($fh); chmod($credentialFile,0600);
        $pdo->commit();
        echo "\nIMPORT SUCCESSFUL\nMess ID: {$messId}\nMess code: {$mess['mess_code']}\nCredentials saved privately: {$credentialFile}\n";
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (isset($credentialFile)&&is_file($credentialFile)) @unlink($credentialFile);
        throw $e;
    }
}

try {
    if (!$opts['file']) throw new RuntimeException('Supply --file=/path/to/smartmess_showcase_dataset.json.');
    $file=realpath($opts['file']);
    if ($file===false||!is_file($file)||!is_readable($file)) throw new RuntimeException('Dataset file not found or unreadable.');
    $d=json_decode((string)file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    if (!is_array($d)) throw new RuntimeException('JSON root must be an object.');
    $s=validateData($d);
    if ($opts['validate-only']) {
        summary($s,'validate-only','not connected');
        echo "\nLOCAL JSON VALIDATION PASSED — MySQL was not contacted.\n";
        exit(0);
    }
    echo "SmartMess showcase importer\nMode: {$opts['mode']}\n";
    $host=ask('MySQL tunnel host',getenv('DB_HOST')?:'127.0.0.1');
    $port=ask('MySQL tunnel port (shown by railway connect)',getenv('DB_PORT')?:'');
    $dbName=ask('MySQL database name',getenv('DB_NAME')?:'railway');
    $dbUser=ask('MySQL username',getenv('DB_USER')?:'root');
    $managerLogin=$opts['manager-login']?:ask('Existing manager Login ID');
    $dbPass=askSecret('Current MySQL password (hidden)');
    if ($host===''||$port===''||!ctype_digit($port)||$dbName===''||$dbUser===''||$managerLogin===''||$dbPass==='') throw new RuntimeException('Connection details and manager Login ID are required.');
    putenv('DB_HOST='.$host); putenv('DB_PORT='.$port); putenv('DB_NAME='.$dbName); putenv('DB_USER='.$dbUser); putenv('DB_PASS='.$dbPass);
    require __DIR__.'/../src/bootstrap.php';
    $pdo=db(); schemaPreflight($pdo); $managerId=dbPreflight($pdo,$managerLogin,$d);
    summary($s,$opts['mode'],$dbName);
    echo "\nPreflight passed. Existing manager ID: {$managerId}\nNo rows have been inserted.\n";
    if ($opts['mode']==='dry-run') { echo "\nDRY RUN PASSED — database was not changed.\n"; exit(0); }
    echo "\nThis creates one new mess, 35 synthetic students, one guard and their historical records.\nExisting messes and records will not be updated or deleted.\n";
    if (ask('Type IMPORT SHOWCASE DATA to continue')!=='IMPORT SHOWCASE DATA') throw new RuntimeException('Confirmation mismatch. Nothing was imported.');
    importShowcase($pdo,$d,$managerId,dirname($file));
} catch (Throwable $e) {
    fwrite(STDERR,"\nIMPORTER STOPPED: {$e->getMessage()}\n");
    exit(1);
}
