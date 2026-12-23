<?php
declare(strict_types=1);
require_once __DIR__.'/config/app.php';
require_login();
$uid=(int)current_user()['id'];$id=(int)($_GET['id']??$_POST['exam_id']??0);$error='';$pdo=require_db_or_message();
$q=$pdo->prepare('SELECT e.*,s.name subject_name FROM exams e JOIN subjects s ON s.id=e.subject_id WHERE e.id=? AND e.is_published=1 AND s.is_published=1');$q->execute([$id]);$exam=$q->fetch();
if(!$exam){http_response_code(404);exit('الاختبار غير متاح.');}

if($_SERVER['REQUEST_METHOD']==='POST'){
    verify_csrf();$attemptId=(int)($_POST['attempt_id']??0);$pdo->beginTransaction();
    try{
        $q=$pdo->prepare('SELECT * FROM exam_attempts WHERE id=? AND exam_id=? AND user_id=? FOR UPDATE');$q->execute([$attemptId,$id,$uid]);$attempt=$q->fetch();
        if(!$attempt||$attempt['status']!=='in_progress')throw new RuntimeException('هذه المحاولة غير نشطة.');
        $deadline=utc_timestamp($attempt['started_at'])+(int)$exam['duration_minutes']*60;
        if(time()>$deadline+10){$pdo->prepare("UPDATE exam_attempts SET status='expired',submitted_at=UTC_TIMESTAMP() WHERE id=?")->execute([$attemptId]);$pdo->commit();redirect('exam-result.php?attempt='.$attemptId);}
        $q=$pdo->prepare('SELECT id,question_type,points,answer_key FROM questions WHERE exam_id=? ORDER BY sort_order,id');$q->execute([$id]);$questions=$q->fetchAll();
        if(!$questions)throw new RuntimeException('لا يحتوي الاختبار على أسئلة بعد.');
        $submitted=is_array($_POST['answers']??null)?$_POST['answers']:[];$score=0.0;$total=0.0;$manual=false;
        foreach($questions as $question){
            $qid=(int)$question['id'];$points=(float)$question['points'];$total+=$points;$given=$submitted[$qid]??null;$correctIds=[];
            if(in_array($question['question_type'],['single','multiple','boolean'],true)){$q=$pdo->prepare('SELECT id FROM question_options WHERE question_id=? AND is_correct=1 ORDER BY id');$q->execute([$qid]);$correctIds=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));}
            $evaluated=evaluate_exam_answer($question['question_type'],$points,$given,$correctIds,$question['answer_key']);
            if($evaluated['manual'])$manual=true;else $score+=(float)$evaluated['awarded'];
            $selected=$evaluated['selected'];$json=$selected?json_encode($selected,JSON_THROW_ON_ERROR):null;
            $pdo->prepare('INSERT INTO attempt_answers(attempt_id,question_id,selected_option_ids,answer_text,awarded_points) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE selected_option_ids=VALUES(selected_option_ids),answer_text=VALUES(answer_text),awarded_points=VALUES(awarded_points)')->execute([$attemptId,$qid,$json,$evaluated['text']!==''?$evaluated['text']:null,$evaluated['awarded']]);
        }
        $passed=$manual?null:((($total>0?100*$score/$total:0)>=(float)$exam['pass_score'])?1:0);$status=$manual?'pending_manual':'graded';
        $pdo->prepare('UPDATE exam_attempts SET submitted_at=UTC_TIMESTAMP(),score=?,total_score=?,passed=?,status=? WHERE id=?')->execute([$score,$total,$passed,$status,$attemptId]);$pdo->commit();
        if($passed===0){try{notify_user($uid,'نتيجة الاختبار','لم تحقق درجة النجاح في اختبار «'.$exam['title'].'». سيظهر موعد الإعادة هنا بعد تحديده من الإدارة.','retake','exam-result.php?attempt='.$attemptId);}catch(Throwable){}}
        redirect('exam-result.php?attempt='.$attemptId);
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$error=$e instanceof RuntimeException?$e->getMessage():'تعذر حفظ الإجابات. حاول مجدداً.';}
}

$attempt=null;$attemptId=(int)($_GET['attempt']??0);
if($attemptId){$q=$pdo->prepare("SELECT * FROM exam_attempts WHERE id=? AND exam_id=? AND user_id=? AND status='in_progress'");$q->execute([$attemptId,$id,$uid]);$attempt=$q->fetch();}
if(!$attempt&&!$error){
    $start=utc_timestamp($exam['starts_at']);$end=utc_timestamp($exam['ends_at']);
    if(($start&&$start>time())||($end&&$end<time())){$error='الاختبار خارج فترة الإتاحة.';}
    else{
        $pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT id,max_attempts,duration_minutes FROM exams WHERE id=? FOR UPDATE');$q->execute([$id]);$locked=$q->fetch();
            $q=$pdo->prepare('SELECT id,started_at FROM exam_attempts WHERE exam_id=? AND user_id=? AND status=\'in_progress\' ORDER BY id DESC LIMIT 1 FOR UPDATE');$q->execute([$id,$uid]);$active=$q->fetch();
            if($active){$pdo->commit();$attempt=$active;$attemptId=(int)$active['id'];}
            else{
                $q=$pdo->prepare('SELECT COUNT(*) FROM exam_attempts WHERE exam_id=? AND user_id=?');$q->execute([$id,$uid]);$count=(int)$q->fetchColumn();
                $q=$pdo->prepare("SELECT id,scheduled_at FROM exam_retake_schedules WHERE exam_id=? AND student_id=? AND status='scheduled' ORDER BY scheduled_at LIMIT 1 FOR UPDATE");$q->execute([$id,$uid]);$retake=$q->fetch();
                if($retake&&utc_timestamp($retake['scheduled_at'])>time())throw new RuntimeException('تم تحديد موعد إعادة الاختبار في '.utc_to_app_display($retake['scheduled_at']));
                if($count>=(int)$locked['max_attempts']&&!$retake)throw new RuntimeException('استنفدت عدد المحاولات المسموح. إذا رسبت، انتظر تحديد موعد الإعادة من الإدارة.');
                $no=$count+1;$pdo->prepare("INSERT INTO exam_attempts(exam_id,user_id,attempt_no,started_at,total_score,status) VALUES(?,?,?,UTC_TIMESTAMP(),0,'in_progress')")->execute([$id,$uid,$no]);$attemptId=(int)$pdo->lastInsertId();
                if($retake)$pdo->prepare("UPDATE exam_retake_schedules SET status='completed' WHERE id=?")->execute([$retake['id']]);$pdo->commit();
                $q=$pdo->prepare('SELECT * FROM exam_attempts WHERE id=?');$q->execute([$attemptId]);$attempt=$q->fetch();
            }
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$error=$e instanceof RuntimeException?$e->getMessage():'تعذر بدء الاختبار.';}
    }
}
$questions=[];
if($attempt){$q=$pdo->prepare('SELECT id,question_text,question_type,points FROM questions WHERE exam_id=? ORDER BY sort_order,id');$q->execute([$id]);$questions=$q->fetchAll();if((int)$exam['shuffle_questions']>0)usort($questions,fn($a,$b)=>strcmp(hash('sha256',$attempt['id'].'-'.$a['id']),hash('sha256',$attempt['id'].'-'.$b['id'])));foreach($questions as &$question){if(in_array($question['question_type'],['single','multiple','boolean'],true)){$oq=$pdo->prepare('SELECT id,option_text FROM question_options WHERE question_id=? ORDER BY sort_order,id');$oq->execute([$question['id']]);$question['options']=$oq->fetchAll();}}unset($question);}
$pageTitle=$exam['title'];require __DIR__.'/includes/header.php';?>
<main id="main-content"><section class="page-head"><div class="container"><div class="breadcrumb"><a href="exams.php">الاختبارات</a> / <?= e($exam['subject_name']) ?></div><h1><?= e($exam['title']) ?></h1><p><?= e($exam['description']) ?></p></div></section><section class="content-section"><div class="container">
<?php if($error): ?><div class="flash flash-error"><?= e($error) ?></div><a class="button button-outline" href="exams.php">العودة إلى الاختبارات</a><?php elseif(!$attempt): ?><div class="empty-state">لا يمكن بدء المحاولة الآن.</div><?php elseif(!$questions): ?><div class="empty-state">لم يضف المدير أسئلة إلى الاختبار حتى الآن.</div><?php else: ?>
<div class="panel"><div class="exam-topline"><span id="exam-clock" class="exam-clock" data-deadline="<?= (int)(utc_timestamp($attempt['started_at'])+(int)$exam['duration_minutes']*60) ?>">الوقت المتبقي</span><span class="form-note" id="answer-progress">أُجيب عن 0 من <?= count($questions) ?> سؤال</span></div><p>انتقل بين الأسئلة، وراجع إجاباتك قبل التسليم.</p><nav class="question-nav" aria-label="التنقل بين الأسئلة"><?php foreach($questions as $i=>$q): ?><a href="#question-<?= (int)$q['id'] ?>" data-question-nav="<?= (int)$q['id'] ?>" aria-label="السؤال <?= $i+1 ?>"><?= $i+1 ?></a><?php endforeach; ?></nav>
<form method="post" id="exam-form"><?= csrf_field() ?><input type="hidden" name="exam_id" value="<?= $id ?>"><input type="hidden" name="attempt_id" value="<?= (int)$attempt['id'] ?>">
<?php foreach($questions as $i=>$q): ?><article class="exam-question" id="question-<?= (int)$q['id'] ?>"><h3><?= $i+1 ?>. <?= e($q['question_text']) ?> <span class="tag"><?= e($q['points']) ?> درجة</span></h3>
<?php if(in_array($q['question_type'],['single','boolean'],true)): foreach($q['options'] as $op): ?><label class="answer-option"><input type="radio" name="answers[<?= (int)$q['id'] ?>]" value="<?= (int)$op['id'] ?>"><span><?= e($op['option_text']) ?></span></label><?php endforeach; elseif($q['question_type']==='multiple'): foreach($q['options'] as $op): ?><label class="answer-option"><input type="checkbox" name="answers[<?= (int)$q['id'] ?>][]" value="<?= (int)$op['id'] ?>"><span><?= e($op['option_text']) ?></span></label><?php endforeach; else: ?><div class="field"><textarea name="answers[<?= (int)$q['id'] ?>]" maxlength="<?= $q['question_type']==='short'?500:10000 ?>" placeholder="اكتب إجابتك هنا"></textarea><?php if($q['question_type']==='essay'): ?><small>السؤال المقالي يراجعه المعلم يدوياً.</small><?php endif; ?></div><?php endif; ?></article><?php endforeach; ?>
<button class="button" type="submit" data-confirm="هل تريد تسليم الاختبار؟ بعد التسليم لا يمكن تعديل الإجابات.">إنهاء الاختبار وتسليم الإجابات</button></form></div><?php endif; ?></div></section></main><?php require __DIR__.'/includes/footer.php';?>
