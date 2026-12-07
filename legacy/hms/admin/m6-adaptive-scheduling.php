<?php
/**
 * M6 Adaptive Scheduling
 * Read-only, event-responsive re-ranking of appointment candidates.
 * It never updates, cancels, moves, or confirms an existing appointment.
 */
session(); include('../include/config.php');
require_once __DIR__ . '/module_bootstrap.php';
require_once __DIR__ . '/hybrid_dss_engine.php';
hms_module_require_roles(array('admin'));
if (!function_exists('m6_e')) { function m6_e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('m6_minutes')) { function m6_minutes($v){ return $v===null?'—':number_format((float)$v,1,',','.').' menit'; } }
$projectRoot=dirname(__DIR__,2);
$selectedDate=isset($_GET['date'])&&preg_match('/^\d{4}-\d{2}-\d{2}$/',$_GET['date'])?$_GET['date']:date('Y-m-d');
$selectedPoli=isset($_GET['poli_id'])?(int)$_GET['poli_id']:0;
$selectedDoctor=isset($_GET['doctor_id'])?(int)$_GET['doctor_id']:0;
$refreshSeconds=30;
// Initialize current timestamp used for active-service elapsed time and past-slot filtering.
$now=time();
$polis=hms_fetch_all($con,"SELECT id,poli_name FROM hms_master_poli WHERE is_active=1 ORDER BY poli_name");
// Doctor filter follows the selected active poli/date schedule, with the same weekly fallback rule as M6.
$doctorDateSql="SELECT DISTINCT d.id,d.doctorName FROM hms_doctor_schedules ds INNER JOIN doctors d ON d.id=ds.doctor_id WHERE ds.is_active=1 AND DATE(ds.available_date)=?";
$doctorDateTypes='s';$doctorDateParams=array($selectedDate);
if($selectedPoli>0){$doctorDateSql.=' AND ds.poli_id=?';$doctorDateTypes.='i';$doctorDateParams[]=$selectedPoli;}
$doctorDateSql.=' ORDER BY d.doctorName';
$doctors=hms_fetch_all($con,$doctorDateSql,$doctorDateTypes,$doctorDateParams);
if(!$doctors){
 $doctorWeeklySql="SELECT DISTINCT d.id,d.doctorName FROM hms_doctor_schedules ds INNER JOIN doctors d ON d.id=ds.doctor_id WHERE ds.is_active=1 AND ds.day_of_week=?";
 $doctorWeeklyTypes='i';$doctorWeeklyParams=array((int)date('w',strtotime($selectedDate)));
 if($selectedPoli>0){$doctorWeeklySql.=' AND ds.poli_id=?';$doctorWeeklyTypes.='i';$doctorWeeklyParams[]=$selectedPoli;}
 $doctorWeeklySql.=' ORDER BY d.doctorName';
 $doctors=hms_fetch_all($con,$doctorWeeklySql,$doctorWeeklyTypes,$doctorWeeklyParams);
}
// Prevent a stale doctor selection from silently filtering out the newly selected poli.
$validDoctorIds=array_map(function($d){return (int)$d['id'];},$doctors);
if($selectedDoctor>0&&!in_array($selectedDoctor,$validDoctorIds,true))$selectedDoctor=0;

// M6 intentionally uses only hms_patient_visits and hms_doctor_schedules.
// Appointment-table dependency is disabled to match the actual HMS schema and study scope.
$appointmentTableExists=false; $appointmentReadOk=false; $appointmentRowCount=null;
$appointmentColumns=array(); $appointmentColumnStatus=array(); $appointmentColumnsReady=false;
$metricsPath=$projectRoot.'/tools/ml/output/m3_model_metrics.json';
$artifactPath=$projectRoot.'/tools/ml/output/m3_model_artifact.json';
$metrics=is_file($metricsPath)?json_decode(file_get_contents($metricsPath),true):null;
$artifact=is_file($artifactPath)?json_decode(file_get_contents($artifactPath),true):null;
$modelReady=is_array($metrics)&&($metrics['status']??'')==='trained'&&is_array($artifact)&&($artifact['status']??'')==='ready';
$python=null;
if(function_exists('exec')){foreach(array('python','python3') as $candidate){$v=array();$rc=1;@exec(escapeshellarg($candidate).' --version 2>&1',$v,$rc);if($rc===0){$python=$candidate;break;}}}

// Pull live visit operational state without joining the appointment table.
$apptSelect="NULL AS appointment_status,NULL AS appointmentTime,NULL AS appointmentDate,NULL AS status_updated_at,NULL AS reschedule_reason,NULL AS cancel_reason";
$appointmentJoin='';
$visitSql="SELECT v.id,NULL AS appointment_id,v.patient_id,v.poli,v.doctor_id,v.status,v.source,v.created_at,v.arrived_at,v.called_at,v.served_at,v.completed_at,v.queue_no, {$apptSelect}
 FROM hms_patient_visits v
 WHERE v.visit_date=? AND v.visit_type='RAWAT_JALAN'";
$visitTypes='s';$visitParams=array($selectedDate);
if($selectedPoli>0){$visitSql.=' AND EXISTS(SELECT 1 FROM hms_master_poli mp WHERE mp.id=? AND (v.poli=mp.poli_name OR v.poli LIKE CONCAT("%",mp.poli_name,"%")))';$visitTypes.='i';$visitParams[]=$selectedPoli;}
if($selectedDoctor>0){$visitSql.=' AND v.doctor_id=?';$visitTypes.='i';$visitParams[]=$selectedDoctor;}
$visitSql.=' ORDER BY v.created_at';
$visits=hms_fetch_all($con,$visitSql,$visitTypes,$visitParams);

// M6 evaluation display intentionally excludes appointment/event counters not supported by the study database schema.
$visitState=$visits;

$scheduleSql="SELECT ds.id AS schedule_id,ds.poli_id,mp.poli_name,ds.doctor_id,d.doctorName,DATE(ds.available_date) schedule_date,ds.start_time,ds.end_time,ds.quota,ds.slot_duration_minutes
 FROM hms_doctor_schedules ds LEFT JOIN hms_master_poli mp ON mp.id=ds.poli_id LEFT JOIN doctors d ON d.id=ds.doctor_id
 WHERE ds.is_active=1 AND DATE(ds.available_date)=?";
$st='s';$sp=array($selectedDate);if($selectedPoli>0){$scheduleSql.=' AND ds.poli_id=?';$st.='i';$sp[]=$selectedPoli;}if($selectedDoctor>0){$scheduleSql.=' AND ds.doctor_id=?';$st.='i';$sp[]=$selectedDoctor;}
$scheduleSql.=' ORDER BY mp.poli_name,d.doctorName,ds.start_time,ds.id';
$scheduleRows=hms_fetch_all($con,$scheduleSql,$st,$sp);
// Fallback to weekly schedule rows only when the selected date has no dated rows.
$scheduleFallback=false;
if(!$scheduleRows){
 $scheduleWeekly="SELECT ds.id AS schedule_id,ds.poli_id,mp.poli_name,ds.doctor_id,d.doctorName,DATE(ds.available_date) schedule_date,ds.start_time,ds.end_time,ds.quota,ds.slot_duration_minutes FROM hms_doctor_schedules ds LEFT JOIN hms_master_poli mp ON mp.id=ds.poli_id LEFT JOIN doctors d ON d.id=ds.doctor_id WHERE ds.is_active=1 AND ds.day_of_week=?";
 $st='i';$sp=array((int)date('w',strtotime($selectedDate)));
 if($selectedPoli>0){$scheduleWeekly.=' AND ds.poli_id=?';$st.='i';$sp[]=$selectedPoli;}
 if($selectedDoctor>0){$scheduleWeekly.=' AND ds.doctor_id=?';$st.='i';$sp[]=$selectedDoctor;}
 $scheduleWeekly.=' ORDER BY mp.poli_name,d.doctorName,ds.start_time,ds.id';
 $scheduleRows=hms_fetch_all($con,$scheduleWeekly,$st,$sp);$scheduleFallback=!!$scheduleRows;
}
// Deduplicate repeated schedule windows (same doctor/poli/time).
$unique=array();foreach($scheduleRows as $s){$key=(int)$s['doctor_id'].'|'.(int)$s['poli_id'].'|'.$s['start_time'].'|'.$s['end_time'];if(!isset($unique[$key])||(int)$s['quota']>(int)$unique[$key]['quota'])$unique[$key]=$s;}

$recommendations=array();$warnings=array();$candidateCount=0;$modelCalls=0;
$weekday=(int)date('w',strtotime($selectedDate));$month=(int)date('n',strtotime($selectedDate));
$candidateRows=array();$batchFeatures=array();

// Stage 1: build all eligible slot feature vectors in PHP. Do not launch
// Python once per candidate; the M3 predictor accepts a JSON batch.
foreach($unique as $s){
 $slotMinutes=max(5,(int)$s['slot_duration_minutes']);$quota=max(0,(int)$s['quota']);
 $start=strtotime($selectedDate.' '.$s['start_time']);$end=strtotime($selectedDate.' '.$s['end_time']);
 if(!$start||!$end||$end<=$start)continue;
 $matched=array();
 foreach($visitState as $v){
  $visitPoli=trim((string)$v['poli']);$schedulePoli=trim((string)$s['poli_name']);
  $poliMatch=$visitPoli===$schedulePoli||($schedulePoli!==''&&stripos($visitPoli,$schedulePoli)!==false);
  if((int)$v['doctor_id']===(int)$s['doctor_id']&&$poliMatch)$matched[]=$v;
 }
 $activeVisits=array_values(array_filter($matched,function($v){return $v['status']!=='BATAL'&&($v['appointment_status']??'')!=='Cancelled';}));
 $queue=0;$checkedIn=0;$late=0;$activeService=0;$serviceDelay=0;$booked=count($activeVisits);$doneMinutes=0.0;
 foreach($activeVisits as $v){
  if(in_array($v['status'],array('MENUNGGU','DIPANGGIL'),true))$queue++;
  if(!empty($v['arrived_at']))$checkedIn++;
  if(!empty($v['arrived_at'])&&!empty($v['appointmentTime'])){
   $bt=strtotime($selectedDate.' '.$v['appointmentTime']);$at=strtotime($v['arrived_at']);
   if($bt!==false&&$at!==false&&$at>$bt+600)$late++;
  }
  if($v['status']==='DILAYANI'&&!empty($v['served_at'])&&empty($v['completed_at'])){
   $activeService++;$servedAt=strtotime($v['served_at']);
   if($servedAt!==false&&($now-$servedAt)/60>$slotMinutes)$serviceDelay++;
  }
  if(!empty($v['served_at'])&&!empty($v['completed_at'])){
   $servedAt=strtotime($v['served_at']);$completedAt=strtotime($v['completed_at']);
   if($servedAt!==false&&$completedAt!==false){$d=($completedAt-$servedAt)/60;if($d>0&&$d<=240)$doneMinutes+=$d;}
  }
 }
 $free=max(0,$quota-$booked);$occupancy=$quota>0?min(100,$booked/$quota*100):100;
 $availability=$quota>0?max(0,100-$occupancy):0;
 $workingMinutes=max(1,($end-$start)/60);
 $utilization=min(100,(($doneMinutes+$activeService*$slotMinutes)/$workingMinutes)*100);
 for($t=$start;$t+$slotMinutes*60<=$end;$t+=$slotMinutes*60){
  $candidateCount++;
  if($selectedDate===date('Y-m-d')&&$t<$now)continue;
  if($free<=0)continue;
  $candidateQueue=max(0,$queue+$late);$hour=(int)date('G',$t);
  $features=array(
   'poli'=>(string)$s['poli_name'],'doctor_id'=>(string)$s['doctor_id'],'source'=>'ONLINE',
   'registration_hour'=>$hour,'weekday'=>$weekday,'month'=>$month,
   'queue_ahead_count'=>$candidateQueue,'slot_duration_minutes'=>$slotMinutes
  );
  $batchFeatures[]=$features;
  $candidateRows[]=array(
   'time'=>date('H:i',$t),'doctor'=>$s['doctorName']?:('Dokter #'.$s['doctor_id']),
   'poli'=>$s['poli_name']?:'Poli tidak terpetakan','features'=>$features,
   'queue'=>$candidateQueue,'checked_in'=>$checkedIn,'late'=>$late,'booked'=>$booked,
   'quota'=>$quota,'free'=>$free,'utilization'=>$utilization,'occupancy'=>$occupancy,
   'service_delay'=>$serviceDelay,'slot_minutes'=>$slotMinutes,'schedule_id'=>(int)$s['schedule_id']
  );
 }
}

// Stage 2: one Python process loads AdaBoost once and predicts every candidate.
$batchPredictions=array();$modelName=(string)($artifact['model_name']??'AdaBoost Regression');
if($candidateRows&&$modelReady&&$python&&function_exists('proc_open')){
 $cmd=escapeshellarg($python).' '.escapeshellarg($projectRoot.'/tools/ml/predict_m3_duration.py');
 $spec=array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w'));
 $proc=@proc_open($cmd,$spec,$pipes,$projectRoot);
 if(is_resource($proc)){
  $payload=json_encode($batchFeatures,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
  if($payload===false)$warnings[]='Data kandidat tidak dapat dikodekan sebagai JSON untuk inferensi M3.';
  else fwrite($pipes[0],$payload);
  fclose($pipes[0]);
  $out=stream_get_contents($pipes[1]);fclose($pipes[1]);
  $err=stream_get_contents($pipes[2]);fclose($pipes[2]);
  $rc=proc_close($proc);$modelCalls=1;$res=json_decode((string)$out,true);
  if($rc===0&&is_array($res)&&($res['status']??'')==='ok'&&isset($res['predictions'])&&is_array($res['predictions'])&&count($res['predictions'])===count($candidateRows)){
   $batchPredictions=$res['predictions'];$modelName=(string)($res['model_name']??$modelName);
  }else{
   $message=is_array($res)?(string)($res['message']??'Respons batch tidak valid atau jumlah prediksi tidak sesuai.'):'Respons Python bukan JSON yang valid.';
   $warnings[]='Inferensi batch M3 gagal: '.$message.($err?' '.$err:'');
  }
 }else{$warnings[]='Proses Python M3 tidak dapat dijalankan oleh PHP (proc_open gagal).';}
}elseif($candidateRows&&$modelReady){$warnings[]='Python atau proc_open tidak tersedia; rekomendasi tidak dihitung.';}

// Stage 3: combine the batch predictions with each candidate and evaluate Fuzzy.
if($batchPredictions){
 foreach($candidateRows as $idx=>$candidate){
  $pred=max(1.0,(float)$batchPredictions[$idx]);$candidateQueue=(int)$candidate['queue'];
  $delay=min(240,($candidateQueue*$pred)+((int)$candidate['service_delay']*(int)$candidate['slot_minutes']));
  $fuzzy=hms_fuzzy_infer(array(
   'duration'=>hms_fuzzy_clamp($pred,0,120),'queue'=>hms_fuzzy_clamp($candidateQueue,0,40),
   'utilization'=>hms_fuzzy_clamp($candidate['utilization'],0,100),
   'occupancy'=>hms_fuzzy_clamp($candidate['occupancy'],0,100),
   'availability'=>hms_fuzzy_clamp($candidate['quota']>0?max(0,100-$candidate['occupancy']):0,0,100),
   'delay'=>hms_fuzzy_clamp($delay,0,240)
  ));
  $suitability=max(0,min(100,100-(float)$fuzzy['crisp']));
  $recommendations[]=array(
   'time'=>$candidate['time'],'doctor'=>$candidate['doctor'],'poli'=>$candidate['poli'],
   'predicted'=>$pred,'suitability'=>$suitability,'pressure'=>$fuzzy['category'],
   'queue'=>$candidateQueue,'checked_in'=>$candidate['checked_in'],'late'=>$candidate['late'],
   'booked'=>$candidate['booked'],'quota'=>$candidate['quota'],'free'=>$candidate['free'],
   'utilization'=>$candidate['utilization'],'occupancy'=>$candidate['occupancy'],
   'delay'=>$delay,'model'=>$modelName,'schedule_id'=>$candidate['schedule_id']
  );
 }
}
usort($recommendations,function($a,$b){if($a['suitability']==$b['suitability'])return strcmp($a['time'],$b['time']);return $a['suitability']<$b['suitability']?1:-1;});
$top=array_slice($recommendations,0,20);
$recomputedAt=date('d-m-Y H:i:s');
// Refresh the page periodically so live changes in appointment/queue state are reflected.
header('Refresh: '.$refreshSeconds.'; url='.basename(__FILE__).'?'.http_build_query(array('date'=>$selectedDate,'poli_id'=>$selectedPoli,'doctor_id'=>$selectedDoctor)));
hms_layout_header('M6 Adaptive Scheduling','admin','operations');
?>
<div class="hms-page-title"><div><h1>M6 — Adaptive Scheduling</h1><div class="text-muted">Rekomendasi slot dihitung ulang dari kunjungan aktual, check-in, antrean, kapasitas jadwal, dan penyelesaian pelayanan terkini.</div></div><a class="btn btn-outline-secondary" href="operations_dashboard.php"><i class="bi bi-arrow-left me-1"></i>Kembali ke Modul Pelayanan</a></div>
<!--<div class="alert alert-info"><strong>Prinsip keselamatan:</strong> Adaptive Scheduling hanya memperbarui peringkat rekomendasi. Appointment yang sudah dikonfirmasi tidak dipindahkan, dibatalkan, atau diubah otomatis. Perubahan jadwal tetap melalui proses reschedule resmi dengan persetujuan.</div>
-->
<form class="hms-card p-3 mb-3" method="get"><div class="row g-3 align-items-end"><div class="col-md-3"><label class="form-label">Tanggal layanan</label><input class="form-control" type="date" name="date" value="<?php echo m6_e($selectedDate);?>"></div><div class="col-md-3"><label class="form-label">Poli</label><select class="form-select" name="poli_id" onchange="this.form.elements['doctor_id'].value='0';this.form.submit();"><option value="0">Semua poli</option><?php foreach($polis as $p){?><option value="<?php echo (int)$p['id'];?>" <?php echo $selectedPoli===(int)$p['id']?'selected':'';?>><?php echo m6_e($p['poli_name']);?></option><?php }?></select></div><div class="col-md-3"><label class="form-label">Dokter</label><select class="form-select" name="doctor_id"><option value="0">Semua dokter</option><?php foreach($doctors as $d){?><option value="<?php echo (int)$d['id'];?>" <?php echo $selectedDoctor===(int)$d['id']?'selected':'';?>><?php echo m6_e($d['doctorName']);?></option><?php }?></select></div><div class="col-md-3"><button class="btn btn-primary" type="submit"><i class="bi bi-arrow-repeat me-1"></i>Hitung ulang sekarang</button> <a class="btn btn-outline-secondary" href="m6-adaptive-scheduling.php">Reset</a></div></div></form>
<!--<div class="alert alert-light border d-flex flex-wrap justify-content-between gap-2">
  <span><i class="bi bi-arrow-repeat me-1"></i>Pembaruan otomatis setiap <?php echo $refreshSeconds;?> 
  detik dan saat tombol hitung ulang ditekan.</span><span class="text-muted">Perhitungan halaman: <?php echo m6_e($recomputedAt);?></span></div>
-->

<?php if(!$modelReady){?><div class="alert alert-warning"><strong>Model M3 belum siap.</strong> Status: <?php echo m6_e($metrics['status']??'belum ada hasil'); ?>. M6 tetap membaca perubahan operasional, tetapi rekomendasi berbasis prediksi belum ditampilkan sampai model M3 valid tersedia.</div><?php }elseif(!$python){?><div class="alert alert-warning">Python tidak terdeteksi pada proses PHP. Pastikan Python tersedia di PATH web server.</div><?php }?>
<?php if($warnings){?><div class="alert alert-warning"><?php echo m6_e(implode(' | ',array_unique($warnings)));?></div><?php }?>

<div class="row g-3 mb-3"><div class="col-md-3"><div class="hms-card hms-stat"><div class="value"><?php echo count($unique);?></div><div class="label">Jadwal dokter aktif</div></div></div><div class="col-md-3"><div class="hms-card hms-stat"><div class="value"><?php echo $candidateCount;?></div><div class="label">Slot kandidat diperiksa</div></div></div><div class="col-md-3"><div class="hms-card hms-stat"><div class="value"><?php echo count($recommendations);?></div><div class="label">Slot berhasil dinilai</div></div></div><div class="col-md-3"><div class="hms-card hms-stat"><div class="value fs-5"><?php echo $modelReady?m6_e($artifact['model_name']??'Model M3 aktif'):'Belum tersedia';?></div><div class="label">Model prediksi</div></div></div></div>
<div class="hms-card p-3 mb-3">
<h2 class="h5">Ringkasan visual M6</h2>
<p class="small text-muted">Visual ringkas dari kandidat slot yang berhasil dihitung menggunakan M3 dan indeks suitability M4. Tidak menampilkan event appointment yang tidak tersedia di basis data.</p>
<?php if($top){ $best=max(array_map(function($r){return (float)$r['suitability'];},$top)); $avgPred=array_sum(array_map(function($r){return (float)$r['predicted'];},$top))/max(1,count($top)); $avgQueue=array_sum(array_map(function($r){return (int)$r['queue'];},$top))/max(1,count($top)); ?>
<div class="row g-3">
<div class="col-md-4"><div class="border rounded p-3"><div class="small text-muted">Slot suitability tertinggi</div><div class="fs-3 fw-bold"><?php echo number_format($best,1,',','.');?> / 100</div><div class="progress" role="progressbar" aria-label="Suitability terbaik"><div class="progress-bar bg-success" style="width:<?php echo $best;?>%"></div></div></div></div>
<div class="col-md-4"><div class="border rounded p-3"><div class="small text-muted">Rata-rata prediksi durasi</div><div class="fs-3 fw-bold"><?php echo number_format($avgPred,1,',','.');?> menit</div></div></div>
<div class="col-md-4"><div class="border rounded p-3"><div class="small text-muted">Rata-rata antrean snapshot kandidat</div><div class="fs-3 fw-bold"><?php echo number_format($avgQueue,1,',','.');?> pasien</div></div></div>
</div>
<div class="mt-3"><h3 class="h6">Suitability pada 10 slot teratas</h3>
<?php foreach(array_slice($top,0,10) as $i=>$r){ ?><div class="d-flex align-items-center gap-2 mb-2"><div style="width:70px" class="small fw-semibold"><?php echo m6_e($r['time']);?></div><div class="progress flex-grow-1" style="height:20px"><div class="progress-bar <?php echo $r['suitability']>=65?'bg-success':($r['suitability']>=40?'bg-warning':'bg-secondary');?>" style="width:<?php echo max(0,min(100,(float)$r['suitability']));?>%"></div></div><div style="width:95px" class="text-end small fw-semibold"><?php echo number_format($r['suitability'],1,',','.');?> / 100</div></div><?php } ?>
</div><?php }else{ ?><div class="alert alert-secondary mb-0">Visualisasi belum tersedia karena belum ada kandidat slot yang berhasil dinilai.</div><?php } ?>
</div>

<div class="hms-card p-3 mb-3"><h2 class="h5">Rekomendasi adaptif — <?php echo m6_e(date('d-m-Y',strtotime($selectedDate)));?></h2><p class="small text-muted">Peringkat dihitung dari prediksi durasi M3 dan indeks tekanan M4. Kondisi antrean, check-in terlambat, pelayanan aktif, penyelesaian, serta kuota dibaca ulang pada setiap siklus pembaruan.</p>
<?php if(!$recommendations){?><div class="alert alert-secondary mb-0"><?php echo $modelReady?'Belum ada slot yang memenuhi syarat untuk direkomendasikan. Periksa jadwal aktif, kuota, model M3, dan ketersediaan slot.':'Rekomendasi menunggu model M3 siap dan data operasional valid.';?></div><?php }else{?><div class="table-responsive"><table class="table table-striped align-middle"><thead><tr><th>Rank</th><th>Waktu</th><th>Poli / Dokter</th><th>Prediksi durasi</th><th>Antrean + terlambat</th><th>Check-in</th><th>Kuota tersedia</th><th>Tekanan</th><th>Slot suitability</th><th>Status rekomendasi</th></tr></thead><tbody><?php foreach($top as $i=>$r){$decision=$r['suitability']>=65?'Direkomendasikan':($r['suitability']>=40?'Alternatif':'Kurang sesuai');?><tr><td><?php echo $i+1;?></td><td><strong><?php echo m6_e($r['time']);?></strong></td><td><?php echo m6_e($r['poli']);?><div class="small text-muted"><?php echo m6_e($r['doctor']);?></div></td><td><?php echo m6_minutes($r['predicted']);?><div class="small text-muted"><?php echo m6_e($r['model']);?></div></td><td><?php echo (int)$r['queue'];?> <span class="small text-muted">(late <?php echo (int)$r['late'];?>)</span></td><td><?php echo (int)$r['checked_in'];?></td><td><?php echo (int)$r['free'];?> / <?php echo (int)$r['quota'];?></td><td><?php echo m6_e($r['pressure']);?></td><td><strong><?php echo number_format($r['suitability'],1,',','.');?> / 100</strong></td><td><span class="badge text-bg-<?php echo $r['suitability']>=65?'success':($r['suitability']>=40?'warning':'secondary');?>"><?php echo $decision;?></span></td></tr><?php }?></tbody></table></div><?php }?></div>
<div class="hms-card p-3"><h2 class="h5">Cara kerja dan batasan M6</h2><p class="mb-2">M6 menghitung ulang peringkat slot berdasarkan prediksi durasi M3, indeks tekanan Fuzzy M4, antrean dan kapasitas yang dibaca dari data kunjungan serta jadwal dokter.</p><p class="small text-muted mb-0"><strong>Batasan:</strong> M6 hanya menghasilkan rekomendasi (read-only). Perubahan jadwal atau kunjungan tetap melalui proses resmi.</p></div>
<?php hms_layout_footer(); ?>
