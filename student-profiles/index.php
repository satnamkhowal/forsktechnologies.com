<?php
declare(strict_types=1);
[$brand,$domain,$color] = require __DIR__.'/brand.php';
require_once __DIR__.'/member.php';
$types=['current'=>'Current student','alumni'=>'Alumni','intern'=>'Internship candidate','placed'=>'Placed student'];
function esc($s){return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function profilesDb(): PDO {
    global $domain;
    $dir=getenv('STUDENT_PROFILE_DIR') ?: dirname(PHP_SAPI==='cli' ? dirname(__DIR__) : $_SERVER['DOCUMENT_ROOT']).'/.student-profiles';
    if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Storage unavailable');
    $root=realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';
    if(PHP_SAPI!=='cli' && (!$root || !realpath($dir) || stripos(realpath($dir).DIRECTORY_SEPARATOR,rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)===0)) throw new RuntimeException('Private storage required');
    $db=new PDO('sqlite:'.$dir.'/'.$domain.'.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec("PRAGMA busy_timeout=3000; CREATE TABLE IF NOT EXISTS profiles(
        slug TEXT PRIMARY KEY, kind TEXT NOT NULL, name TEXT NOT NULL, course TEXT NOT NULL,
        enrollment TEXT NOT NULL UNIQUE, skills TEXT, project TEXT, role TEXT, company TEXT,
        consent_at TEXT NOT NULL, published_at TEXT, source TEXT)");
    $db->exec("PRAGMA foreign_keys=ON;
        CREATE TABLE IF NOT EXISTS accounts(slug TEXT PRIMARY KEY REFERENCES profiles(slug) ON DELETE CASCADE, secret TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS attempts(ip TEXT, stamp INTEGER)");
    return $db;
}
if(PHP_SAPI==='cli'){
    $db=profilesDb();
    $cmd=$argv[1]??'list';
    if($cmd==='list'){
        foreach($db->query('SELECT slug,kind,name,course,published_at FROM profiles') as $row) echo json_encode($row,JSON_UNESCAPED_UNICODE),PHP_EOL;
        exit;
    }
    if($cmd==='activate' && isset($argv[2])){
        $pw=trim((string)fgets(STDIN));
        if(strlen($pw)<12 || strlen($pw)>72)exit("Use 12 to 72 bytes via stdin.\n");
        $q=$db->prepare('INSERT OR IGNORE INTO accounts SELECT slug,? FROM profiles WHERE slug=?');
        $q->execute([password_hash($pw,PASSWORD_DEFAULT),$argv[2]]);
        exit($q->rowCount()." activated\n");
    }
    $queries=['reject'=>"DELETE FROM profiles WHERE slug=? AND published_at IS NULL",'review'=>'SELECT * FROM profiles WHERE slug=?','publish'=>"UPDATE profiles SET published_at=datetime('now') WHERE slug=? AND published_at IS NULL",'unpublish'=>'UPDATE profiles SET published_at=NULL WHERE slug=?'];
    if(!isset($queries[$cmd],$argv[2])) exit("Use list, review SLUG, publish SLUG, unpublish SLUG or reject SLUG\n");
    $stmt=$db->prepare($queries[$cmd]);$stmt->execute([$argv[2]]);
    echo $cmd==='review'?json_encode($stmt->fetch(),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE):$stmt->rowCount().' changed',PHP_EOL;
    exit;
}
ini_set('display_errors','0');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; font-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(!preg_match('~^(/(?:[a-zA-Z0-9._-]+/)*student-profiles/)([a-z0-9.-]*)/?$~D',$path,$m)){http_response_code(404);exit;}
$base=$m[1];$slug=$m[2];
$canonical='https://'.$domain.'/student-profiles/';
$register=$slug==='register';
$map=$slug==='sitemap.xml';
$public=false;$students=[];$person=null;$error='';$receipt='';
$login=$slug==='login';$account=in_array($slug,['account','logout'],true);
$filter=isset($types[$slug]);
if($register||$login||$account){
    header('Cache-Control: no-store');
    session_name('studentprofile');
    session_start(['cookie_path'=>$base,'cookie_httponly'=>true,'cookie_secure'=>!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off','cookie_samesite'=>'Lax','use_strict_mode'=>true]);
    $_SESSION['csrf']??=bin2hex(random_bytes(32));
    $receipt=$_SESSION['receipt']??'';unset($_SESSION['receipt']);
}
function field($key){return is_string($_POST[$key]??null)?trim($_POST[$key]):'';}
try{
    $db=profilesDb();
    if($login||$account){
        $me=privateArea($db,$slug);
    }elseif($register && $_SERVER['REQUEST_METHOD']==='POST'){
        if(!hash_equals($_SESSION['csrf'],field('csrf')) || field('website')!==''){http_response_code(403);exit('Reload the form and try again.');}
        $kind=field('kind');
        $data=[];
        foreach(['name'=>75,'course'=>100,'enrollment'=>60,'skills'=>160,'project'=>650,'role'=>80,'company'=>100] as $key=>$limit){
            $v=field($key);
            if(($kind==='current' && in_array($key,['role','company'],true)))$v='';
            if(($v==='' && !($kind==='alumni' && in_array($key,['company','role'],true)) && !($key==='company' && $kind==='intern') && !($kind==='current' && in_array($key,['role','company'],true))) || !preg_match('/^.{0,'.$limit.'}$/usD',$v))$error='Complete the required fields within the limits shown.';
            $data[$key]=$v;
        }
        if(!preg_match('/[\p{L}]/u',$data['name']) || !preg_match('/[\p{L}\p{N}]/u',$data['enrollment'])) $error='Enter your name and enrolment ID.';
        if(!isset($types[$kind]) || field('consent')!=='yes')$error='Choose a profile type and confirm publication consent.';
        $pw=$_POST['password']??'';
        if(!is_string($pw)||strlen(trim($pw))<12||strlen($pw)>72||str_contains($pw,chr(0)))$error='Use a password of 12 to 72 bytes.';
        if(!$error){
            $source=hash('sha256',$_SERVER['REMOTE_ADDR'].gmdate('Y-m-d').$domain);
            $count=$db->prepare('SELECT count(*) FROM profiles WHERE source=?');
            $count->execute([$source]);
            if($count->fetchColumn()>=50){http_response_code(429);$error='Submission limit reached. Please contact your institute.';}
            else {
                $stem=trim(preg_replace('/[^a-z0-9]+/','-',strtolower($data['name'])),'-') ?: 'student';
                $id=$stem.'-'.bin2hex(random_bytes(5));
                $data['enrollment']=strtoupper($data['enrollment']);
                $insert=$db->prepare("INSERT INTO profiles(slug,kind,name,course,enrollment,skills,project,role,company,consent_at,source) VALUES(?,?,?,?,?,?,?,?,?,datetime('now'),?) ON CONFLICT(enrollment) DO NOTHING");
                $secret=password_hash($pw,PASSWORD_DEFAULT);
                $db->beginTransaction();
                $insert->execute(array_merge([$id,$kind],array_values($data),[$source]));
                $_SESSION['receipt']=$insert->rowCount()?$id:'duplicate';
                if($_SESSION['receipt']!== 'duplicate'){
                    $db->prepare('INSERT INTO accounts VALUES(?,?)')->execute([$id,$secret]);
                }
                $db->commit();
                header('Location: /'.ltrim($base,'/').'register/',true,303);
                exit;
            }
        }
    }elseif(!$register){
        if($slug===''||$map||$filter){
            $students=$db->query('SELECT slug,kind,name,course,skills,role,company,published_at FROM profiles WHERE published_at IS NOT NULL ORDER BY published_at DESC')->fetchAll();
            if($map){
                header('Content-Type: application/xml; charset=utf-8');
                echo '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
                foreach($students as $s)echo '<url><loc>',esc($canonical.$s['slug'].'/'),'</loc><lastmod>',substr($s['published_at'],0,10),'</lastmod></url>';
                exit('</urlset>');
            }
            if($filter){
                $students=array_filter($students,fn($s)=>$s['kind']===$slug);
                $canonical.=$slug.'/';
            }
            $public=(bool)$students;
        }else{
            $stmt=$db->prepare('SELECT name,kind,course,skills,project,role,company FROM profiles WHERE slug=? AND published_at IS NOT NULL');
            $stmt->execute([$slug]);$person=$stmt->fetch();
            if(!$person)http_response_code(404);
            else {$public=true;$canonical.=$slug.'/';}
        }
    }
}catch(Throwable $exception){
    http_response_code(503);header('Retry-After: 600');header('X-Robots-Tag: noindex');
    exit('Student profiles are temporarily unavailable. Please check back later.');
}
$title=$person?$person['name'].' · '.($person['role']?:$person['course']):($register?'Register your student profile':($slug?'Profile unavailable':'Student profiles'));
if($login)$title='Student login';
if($account)$title='My profile';
if($filter)$title=$slug==='alumni'?'Alumni':$types[$slug].'s';
$summary=$person?$types[$person['kind']].' at '.$brand.'. '.$person['course'].'. Skills include '.$person['skills'].'.':'Explore student projects, internships and placement stories at '.$brand.'.';
if($filter)$summary=$title.' at '.$brand.'. Browse courses, project portfolios and skills.';
if($login)$canonical.='login/';
if($register)$canonical.='register/';
?><!doctype html><html lang="en-IN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=esc($title.' | '.$brand)?></title>
<meta name="description" content="<?=esc($summary)?>">
<meta name="robots" content="<?=$public?'index,follow':'noindex,follow'?>">
<?php if(!$account&&http_response_code()!==404): ?><link rel="canonical" href="<?=esc($canonical)?>"><?php endif ?>
<meta property="og:title" content="<?=esc($title)?>"><meta property="og:description" content="<?=esc($summary)?>">
<?php if($person):
$entity=['@type'=>'Person','name'=>$person['name'],'url'=>$canonical,'knowsAbout'=>array_map('trim',explode(',',$person['skills']))];
if($person['kind']==='alumni')$entity['alumniOf']=['@type'=>'EducationalOrganization','name'=>$brand];
if($person['kind']==='placed'){$entity['jobTitle']=$person['role'];$entity['worksFor']=['@type'=>'Organization','name'=>$person['company']];}
?>
<meta property="og:type" content="profile"><meta property="og:url" content="<?=esc($canonical)?>">
<script type="application/ld+json"><?=json_encode(['@context'=>'https://schema.org','@type'=>'ProfilePage','url'=>$canonical,'mainEntity'=>$entity],JSON_HEX_TAG|JSON_UNESCAPED_SLASHES)?></script>
<?php endif ?>
<link rel="stylesheet" href="<?=esc($base)?>profile.css?v=6">
</head><body><header><div class="top"><a class="brand" href="/"><img src="/assets/images/logo/forsk-technologies-horizontal-logo-blue-black-green-ai-agi-white-background.png" alt="<?=esc($brand)?>"></a>
<nav aria-label="Main"><a href="/">Home</a>
<a href="/portfolio.html">Portfolio</a>
<a href="/contact.html">Contact</a></nav>
<a class="access" href="<?=esc($base)?><?=$account?'account':'login'?>/"><?=$account?'My account':'Student login ↗'?></a></div></header>
<main><nav class="crumb" aria-label="Breadcrumb"><a href="/">Home</a> / <a href="<?=esc($base)?>">Student profiles</a><?php if($slug): ?> / <?=esc($person?$person['name']:$title)?><?php endif ?></nav>
<?php if($person): ?>
<article class="<?=esc($person['kind'])?>">
<section class="hero"><div class="badge"><?=esc($types[$person['kind']])?></div>
<h1><?=esc($person['name'])?></h1><p><?=esc($person['course'])?></p></section>
<div class="grid"><section><h2><?=['alumni'=>'Graduate project','current'=>'What I’m building','intern'=>'Internship project','placed'=>'Portfolio project'][$person['kind']]?></h2>
<p><?=nl2br(esc($person['project']))?></p></section><section>
<?php if($person['role']): ?><h2><?=$person['kind']==='intern'?'Internship focus':($person['kind']==='alumni'?'After graduation':'Placement')?></h2><strong><?=esc($person['role'])?></strong><p><?=esc($person['company'])?></p><?php endif ?>
<h2>Skills</h2><?php foreach(array_filter(array_map('trim',explode(',',$person['skills']))) as $skill): ?><span class="tag"><?=esc($skill)?></span><?php endforeach ?></section></div>
</article>
<?php elseif($login): ?>
<section class="signin"><span class="badge">Student portal</span><h1>Welcome back</h1>
<p>Sign in to update your project and check your profile status.</p>
<?php if($error): ?><p role="alert"><?=esc($error)?></p><?php endif ?>
<form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>">
<label>Enrolment ID<input name="enrollment" autocomplete="username" maxlength="60" required></label>
<label>Password<input type="password" name="password" autocomplete="current-password" required></label>
<button>Sign in →</button></form>
<p>New student? <a href="<?=esc($base)?>register/">Create your account</a></p>
<small>Registered before passwords were introduced? Contact your coordinator to activate access.</small></section>
<?php elseif($account): ?>
<section class="hero"><span class="badge"><?=esc($types[$me['kind']])?> · <?=$me['published_at']?'Published':'Awaiting review'?></span>
<h1><?=esc($me['name'])?></h1><p><?=esc($me['course'])?></p>
<?php if($me['published_at']): ?><a class="button" href="<?=esc($base.$me['slug'])?>/">View public profile ↗</a>
<?php else: ?><p>Your reserved URL will open after verification.</p><code><?=esc($canonical.$me['slug'].'/')?></code><?php endif ?></section>
<div class="grid"><section><h2>My portfolio</h2>
<?php if($error): ?><p role="alert"><?=esc($error)?></p><?php endif ?>
<form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>">
<label>Skills<input name="skills" maxlength="160" value="<?=esc($me['skills'])?>" required></label>
<label>Project<textarea name="project" rows="6" maxlength="650" required><?=esc($me['project'])?></textarea></label>
<p>Saving hides the public page until your coordinator reviews your changes.</p>
<button name="action" value="edit">Save for review</button></form></section>
<section><h2>Account</h2><p><?=esc(implode(' · ',array_filter([$me['role'],$me['company']])))?></p>
<?php if($me['published_at']): ?><form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><button name="action" value="hide">Hide profile</button></form><?php endif ?>
<form method="post" action="<?=esc($base)?>logout/"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><button>Sign out</button></form></section></div>

<?php elseif($register): ?>
<section><span class="badge">Enrolled students</span><h1>Create your profile</h1>
<?php if($receipt): ?>
<h2><?=$receipt==='duplicate'?'Contact your course coordinator':'Submitted for review'?></h2>
<?php if($receipt!=='duplicate'): ?><p>Save your profile URL. It will open after the team verifies your enrolment and approves your details.</p><code><?=esc('https://'.$domain.$base.$receipt.'/')?></code><p><a href="<?=esc($base)?>login/">Sign in to your account →</a></p>
<?php else: ?><p>Ask your coordinator to check your registration before submitting again.</p><?php endif ?>
<?php else: ?>
<p>Share one project and the skills you used. Your coordinator will check your details before publication.</p>
<?php if($error): ?><p role="alert"><?=esc($error)?></p><?php endif ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input hidden name="website" autocomplete="off">
<label>Profile type<select name="kind" id="kind"><?php foreach($types as $id=>$label): ?><option value="<?=$id?>" <?=(field('kind')?:($_GET['type']??'current'))===$id?'selected':''?>><?=$label?></option><?php endforeach ?></select></label>
<div class="pair">
<?php foreach(['name'=>['Public name',75],'enrollment'=>['Enrolment ID · private',60],'course'=>['Course or programme',100],'skills'=>['Skills, separated by commas',160],'role'=>['Role · required for interns and placements',80],'company'=>['Company · required for placements',100]] as $key=>[$label,$max]): ?>
<label><?=$label?><input name="<?=$key?>" maxlength="<?=$max?>" value="<?=esc(field($key))?>" <?=in_array($key,['role','company'])?'':'required'?>></label>
<?php endforeach ?></div>
<label>Account password · 12–72 bytes<input type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
<label>Project · what did you build, how did you build it and what did you learn?<textarea name="project" rows="5" required maxlength="650"><?=esc(field('project'))?></textarea></label>
<p>Keep phone numbers, email addresses and private client details out of public fields.</p>
<label class="check"><input type="checkbox" name="consent" value="yes" required> I consent to public display and search indexing of my profile after verification. My enrolment ID stays private.</label>
<button>Submit for review →</button></form><script defer src="<?=esc($base)?>form.js?v=4"></script>
<?php endif ?></section>
<?php elseif($slug && !$filter): ?><section><h1>Profile unavailable</h1><a href="<?=esc($base)?>">Browse published profiles</a></section>
<?php else:
$labels=['current'=>'Current students','alumni'=>'Alumni','placed'=>'Placed students','intern'=>'Internship candidates'];
$notes=['current'=>'Coursework and projects in progress','alumni'=>'Graduate portfolios and career journeys','placed'=>'New roles and hiring companies','intern'=>'Internship interests and practical skills'];
$icons=['current'=>'M2 9l10-5 10 5-10 5z M6 11v6q6 5 12 0v-6 M22 9v8','alumni'=>'M12 2l3 6 7 1-5 5 1 7-6-3-6 3 1-7-5-5 7-1z','placed'=>'M3 7h18v13H3z M8 7V4h8v3 M3 11q9 5 18 0 M12 12v4','intern'=>'M8 6l-6 6 6 6 M16 6l6 6-6 6 M14 3l-4 18'];
?>
<section class="hero"><div class="visual " aria-hidden="true"><img src="/assets/images/business_consulting_hero_image_1.webp" alt=""></div><span class="badge"><?=esc($brand)?> / Community</span><h1><?=$filter?$labels[$slug]:'Student profiles'?></h1>
<p><?=$filter?$notes[$slug]:'Meet the people behind the projects. Explore their coursework, internships and first roles.'?></p>
<a class="button" href="<?=esc($base)?>register/<?=$filter?'?type='.$slug:''?>">Create your profile ↗</a> <a class="light" href="<?=esc($base)?>login/">Student login →</a></section>
<nav class="paths" aria-label="Browse by profile type">
<?php foreach($labels as $k=>$label): ?>
<a class="card <?=$k?>" href="<?=esc($base.$k)?>/" <?=$slug===$k?'aria-current="page"':''?>>
<svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" aria-hidden="true"><path d="<?=$icons[$k]?>"/></svg>
<strong><?=$label?> ↗</strong><small><?=$notes[$k]?></small></a>
<?php endforeach ?></nav>
<?php if($filter): ?><a href="<?=esc($base)?>">← All profiles</a><?php endif ?>
<?php foreach($labels as $kind=>$label): $group=array_filter($students,fn($s)=>$s['kind']===$kind);if(!$group)continue;?>
<h2><?=$label?></h2><div class="grid"><?php foreach($group as $s): ?>
<a class="card <?=esc($kind)?>" href="<?=esc($base.$s['slug'])?>/"><strong><?=esc($s['name'])?> ↗</strong><p><?=esc($s['course'])?></p>
<?=esc(implode(' · ',array_filter([$s['role'],$s['company']])))?><div>
<?php foreach(array_slice(explode(',',$s['skills']),0,4) as $skill): ?><span class="tag"><?=esc(trim($skill))?></span><?php endforeach ?></div></a>
<?php endforeach ?></div><?php endforeach ?>
<?php if(!$students): ?><section class="empty"><h2>Have a project to share?</h2><p>Verified profiles will appear here. Use your enrolment ID to submit your work.</p><a href="<?=esc($base)?>register/">Join the directory →</a></section><?php endif; endif ?>
</main><footer><div class="bottom"><strong><?=esc($brand)?></strong><nav aria-label="Students"><a href="<?=esc($base)?>">Student profiles</a><a href="<?=esc($base)?>register/">Register</a><a href="<?=esc($base)?>login/">Sign in</a></nav></div></footer></body></html>
