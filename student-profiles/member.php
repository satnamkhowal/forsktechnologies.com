<?php
function redirectMember(string $route): void {
    global $base;
    header('Location: '.$base.$route.'/',true,303);
    exit;
}
function signIn(string $slug): void {
    session_regenerate_id(true);
    $_SESSION=['member'=>$slug,'csrf'=>bin2hex(random_bytes(32)),'last'=>time()];
}
function privateArea(PDO $db,string $route): array {
    global $error;
    $post=$_SERVER['REQUEST_METHOD']==='POST';
    if($post && !hash_equals($_SESSION['csrf'],field('csrf'))){http_response_code(403);exit('Reload this page.');}
    if($route==='logout' && $post){
        $_SESSION=[];
        session_destroy();
        redirectMember('login');
    }
    if(($_SESSION['last']??0)<time()-3600) unset($_SESSION['member']);
    if($route==='login' && $post){
        $id=strtoupper(field('enrollment'));
        $ip=hash('sha256',$_SERVER['REMOTE_ADDR']);
        $db->exec('DELETE FROM attempts WHERE stamp < '.(time()-900));
        $attempt=$db->prepare('INSERT INTO attempts VALUES(?,?)');
        $attempt->execute([$ip,time()]);
        $count=$db->prepare('SELECT COUNT(*) FROM attempts WHERE ip=?');
        $count->execute([$ip]);
        if($count->fetchColumn()>20){
            http_response_code(429);
            $error='Please wait 15 minutes before trying again.';
        }else{
            $q=$db->prepare('SELECT profiles.slug,secret FROM profiles JOIN accounts USING(slug) WHERE enrollment=?');
            $q->execute([$id]);
            $row=$q->fetch();
            $pw=$_POST['password']??'';
            if(is_string($pw) && strlen($pw)<=72 && $row && password_verify($pw,$row['secret'])){
                signIn($row['slug']);
                redirectMember('account');
            }
            $error='Check your enrolment ID and password. For account help, contact your coordinator.';
        }
    }
    if($route==='login')return [];
    if(empty($_SESSION['member']))redirectMember('login');
    $_SESSION['last']=time();
    $q=$db->prepare('SELECT * FROM profiles WHERE slug=?');
    $q->execute([$_SESSION['member']]);
    $me=$q->fetch();
    if(!$me)redirectMember('login');
    if($post && field('action')==='hide'){
        $db->prepare('UPDATE profiles SET published_at=NULL WHERE slug=?')->execute([$me['slug']]);
        redirectMember('account');
    }
    if($post && field('action')==='edit'){
        $skills=field('skills');$project=field('project');
        if(!preg_match('/^.{1,160}$/usD',$skills)||!preg_match('/^.{1,650}$/usD',$project)){
            $error='Add both skills and a project within the length limits.';
        }else{
            $db->prepare('UPDATE profiles SET skills=?,project=?,published_at=NULL WHERE slug=?')->execute([$skills,$project,$me['slug']]);
            redirectMember('account');
        }
    }
    return $me;
}

