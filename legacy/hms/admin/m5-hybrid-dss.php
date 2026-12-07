<?php
/**
 * M5 Hybrid DSS: AdaBoost Regression -> Predicted Service Duration -> Fuzzy Mamdani
 * -> Slot Suitability -> Appointment Recommendation.
 * Read-only decision support: does not create bookings or modify SIMRS records.
 */
session(); include('../include/config.php');
require_once __DIR__ . '/module_bootstrap.php';
require_once __DIR__ . '/hybrid_dss_engine.php';
hms_module_require_roles(array('admin'));
if (!function_exists('m5_e')) { function m5_e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
$projectRoot = dirname(__DIR__, 2);
$selectedDate = isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/',$_GET['date']) ? $_GET['date'] : date('Y-m-d');
$selectedPoli = isset($_GET['poli_id']) ? (int)$_GET['poli_id'] : 0;
$selectedDoctor = isset($_GET['doctor_id']) ? (int)$_GET['doctor_id'] : 0;
$polis = hms_fetch_all($con,"SELECT id,poli_name FROM hms_master_poli WHERE is_active=1 ORDER BY poli_name");
// Dokter pada dropdown hanya yang memiliki jadwal aktif untuk tanggal/poli filter.
$doctorSql="SELECT DISTINCT d.id,d.doctorName FROM hms_doctor_schedules ds JOIN doctors d ON d.id=ds.doctor_id WHERE ds.is_active=1 AND (DATE(ds.available_date)=? OR ds.day_of_week=?)";
$doctorTypes='si';$doctorParams=array($selectedDate,(int)date('w',strtotime($selectedDate)));
if($selectedPoli>0){$doctorSql.=' AND ds.poli_id=?';$doctorTypes.='i';$doctorParams[]=$selectedPoli;}
$doctorSql.=' ORDER BY d.doctorName';
$doctors=hms_fetch_all($con,$doctorSql,$doctorTypes,$doctorParams);
$doctorIds=array_map(function($x){return (int)$x['id'];},$doctors);
if($selectedDoctor>0&&!in_array($selectedDoctor,$doctorIds,true))$selectedDoctor=0;
$metricsPath=$projectRoot.'/tools/ml/output/m3_model_metrics.json';
$artifactPath=$projectRoot.'/tools/ml/output/m3_model_artifact.json';
$metrics=is_file($metricsPath)?json_decode(file_get_contents($metricsPath),true):null;
$artifact=is_file($artifactPath)?json_decode(file_get_contents($artifactPath),true):null;
$modelReady=is_array($metrics)&&($metrics['status']??'')==='trained'&&is_array($artifact)&&($artifact['status']??'')==='ready';
$pythonCandidates=array('python','python3'); $python=null;
if(function_exists('exec')){ foreach($pythonCandidates as $candidate){ $v=array(); $rc=1; @exec(escapeshellarg($candidate).' --version 2>&1',$v,$rc); if($rc===0){$python=$candidate;break;} }}
$schedules=array();
$sql="SELECT ds.id AS schedule_id,ds.poli_id,mp.poli_name,ds.doctor_id,d.doctorName,DATE(ds.available_date) AS schedule_date,
 ds.start_time,ds.end_time,ds.quota,ds.slot_duration_minutes
 FROM hms_doctor_schedules ds
 LEFT JOIN hms_master_poli mp ON mp.id=ds.poli_id
 LEFT JOIN doctors d ON d.id=ds.doctor_id
 WHERE ds.is_active=1 AND DATE(ds.available_date)=?";
$types='s';$params=array($selectedDate);
if($selectedPoli>0){$sql.=' AND ds.poli_id=?';$types.='i';$params[]=$selectedPoli;}
if($selectedDoctor>0){$sql.=' AND ds.doctor_id=?';$types.='i';$params[]=$selectedDoctor;}
$sql.=' ORDER BY mp.poli_name,d.doctorName,ds.start_time,ds.id';
$datedRows=hms_fetch_all($con,$sql,$types,$params);
// Combine date-specific schedules and active weekly schedules for the selected weekday.
// Date-specific rows take precedence for the same doctor/poli/time window.
$scheduleFallback=false;
$sqlWeekly="SELECT ds.id AS schedule_id,ds.poli_id,mp.poli_name,ds.doctor_id,d.doctorName,DATE(ds.available_date) AS schedule_date,ds.start_time,ds.end_time,ds.quota,ds.slot_duration_minutes FROM hms_doctor_schedules ds LEFT JOIN hms_master_poli mp ON mp.id=ds.poli_id LEFT JOIN doctors d ON d.id=ds.doctor_id WHERE ds.is_active=1 AND ds.day_of_week=?";
$types='i';$params=array((int)date('w',strtotime($selectedDate)));
if($selectedPoli>0){$sqlWeekly.=' AND ds.poli_id=?';$types.='i';$params[]=$selectedPoli;}
if($selectedDoctor>0){$sqlWeekly.=' AND ds.doctor_id=?';$types.='i';$params[]=$selectedDoctor;}
$sqlWeekly.=' ORDER BY mp.poli_name,d.doctorName,ds.start_time,ds.id';
$weeklyRows=hms_fetch_all($con,$sqlWeekly,$types,$params);
$scheduleRows=$datedRows;
$datedKeys=array(); foreach($datedRows as $r){$datedKeys[(int)$r['doctor_id'].'|'.(int)$r['poli_id'].'|'.$r['start_time'].'|'.$r['end_time']]=true;}
foreach($weeklyRows as $r){$k=(int)$r['doctor_id'].'|'.(int)$r['poli_id'].'|'.$r['start_time'].'|'.$r['end_time']; if(!isset($datedKeys[$k])){$scheduleRows[]=$r;$scheduleFallback=true;}}
// Collapse duplicate schedule windows. Dated rows are first and take precedence;
// duplicate weekly rows are collapsed without inflating quota/candidate count.
$unique=array(); foreach($scheduleRows as $s){$k=(int)$s['doctor_id'].'|'.(int)$s['poli_id'].'|'.$s['start_time'].'|'.$s['end_time']; if(!isset($unique[$k]))$unique[$k]=$s; elseif(!isset($datedKeys[$k])&&(int)$s['quota']>(int)$unique[$k]['quota'])$unique[$k]=$s;}
$recommendations=array();$warnings=array();$totalCandidates=0;$candidateInputs=array();if($scheduleFallback)$warnings[]="Jadwal tanggal spesifik tidak tersedia; memakai fallback jadwal mingguan (day_of_week). Verifikasi jadwal sebelum keputusan.";
$weekday=(int)date('w',strtotime($selectedDate));$month=(int)date('n',strtotime($selectedDate));
foreach($unique as $s){
 $durationSlot=max(5,(int)$s['slot_duration_minutes']);$quota=max(0,(int)$s['quota']);
 $start=strtotime($selectedDate.' '.$s['start_time']);$end=strtotime($selectedDate.' '.$s['end_time']);
 if(!$start||!$end||$end<=$start)continue;
 $visits=hms_fetch_all($con,"SELECT id,status,created_at,served_at,completed_at FROM hms_patient_visits WHERE visit_date=? AND visit_type='RAWAT_JALAN' AND doctor_id=? AND (poli=? OR poli LIKE CONCAT('%',?,'%')) AND status<>'BATAL' ORDER BY created_at",'siss',array($selectedDate,(int)$s['doctor_id'],$s['poli_name'],$s['poli_name']));
 $booked=count($visits);$queue=0;$doneMinutes=0.0;$active=0;
 foreach($visits as $v){if(in_array($v['status'],array('MENUNGGU','DIPANGGIL'),true))$queue++;if($v['status']==='DILAYANI'&&!empty($v['served_at'])&&empty($v['completed_at']))$active++;if(!empty($v['served_at'])&&!empty($v['completed_at'])){$d=(strtotime($v['completed_at'])-strtotime($v['served_at']))/60;if($d>0&&$d<=240)$doneMinutes+=$d;}}
 $slotCount=(int)floor(($end-$start)/($durationSlot*60)); if($slotCount<1)$slotCount=max(1,$quota);
 $free=max(0,$quota-$booked);$occupancy=$quota>0?min(100,($booked/$quota)*100):100;$availability=$quota>0?max(0,100-$occupancy):0;
 $utilization=min(100,(($doneMinutes+$active*$durationSlot)/max(1,(($end-$start)/60)))*100);
 for($t=$start;$t+$durationSlot*60<=$end;$t+=$durationSlot*60){
   $totalCandidates++;$hour=(int)date('G',$t);
   $candidateQueue=$queue;
   $features=array('poli'=>(string)$s['poli_name'],'doctor_id'=>(string)$s['doctor_id'],'source'=>'ONLINE','registration_hour'=>$hour,'weekday'=>$weekday,'month'=>$month,'queue_ahead_count'=>$candidateQueue,'slot_duration_minutes'=>$durationSlot);
   $candidateInputs[]=array('features'=>$features,'timestamp'=>$t,'queue'=>$candidateQueue,'utilization'=>$utilization,'occupancy'=>$occupancy,'availability'=>$availability,'booked'=>$booked,'quota'=>$quota,'free'=>$free,'schedule_id'=>(int)$s['schedule_id'],'doctor_id'=>(int)$s['doctor_id'],'doctor'=>$s['doctorName']?:('Dokter #'.$s['doctor_id']),'poli'=>$s['poli_name']?:'Poli tidak terpetakan');
 }
}

// Batch inference: one Python process and one model load for all candidate slots.
if($candidateInputs && $modelReady && $python && function_exists('proc_open')){
    $payload=array(); foreach($candidateInputs as $candidate){$payload[]=$candidate['features'];}
    $cmd=escapeshellarg($python).' '.escapeshellarg($projectRoot.'/tools/ml/predict_m3_duration.py');
    $spec=array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w'));
    $proc=@proc_open($cmd,$spec,$pipes,$projectRoot);
    if(is_resource($proc)){
        fwrite($pipes[0],json_encode($payload));fclose($pipes[0]);
        $out=stream_get_contents($pipes[1]);fclose($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[2]);
        $rc=proc_close($proc);$batchResult=json_decode($out,true);
        if($rc===0 && is_array($batchResult) && ($batchResult['status']??'')==='ok' && is_array($batchResult['predictions']??null)){
            foreach($candidateInputs as $i=>$candidate){
                if(!isset($batchResult['predictions'][$i]) || !is_numeric($batchResult['predictions'][$i])) continue;
                $pred=(float)$batchResult['predictions'][$i];
                $fuzzy=hms_fuzzy_infer(array('duration'=>hms_fuzzy_clamp($pred,0,120),'queue'=>hms_fuzzy_clamp($candidate['queue'],0,40),'utilization'=>hms_fuzzy_clamp($candidate['utilization'],0,100),'occupancy'=>hms_fuzzy_clamp($candidate['occupancy'],0,100),'availability'=>hms_fuzzy_clamp($candidate['availability'],0,100),'delay'=>hms_fuzzy_clamp(min(240,$candidate['queue']*$pred),0,240)));
                $recommendations[]=array('date'=>$selectedDate,'time'=>date('H:i',$candidate['timestamp']),'doctor'=>$candidate['doctor'],'doctor_id'=>$candidate['doctor_id'],'poli'=>$candidate['poli'],'predicted'=>$pred,'suitability'=>100-(float)$fuzzy['crisp'],'pressure'=>$fuzzy['category'],'active_rules'=>$fuzzy['active_rules'],'queue'=>$candidate['queue'],'booked'=>$candidate['booked'],'quota'=>$candidate['quota'],'free'=>$candidate['free'],'utilization'=>$candidate['utilization'],'occupancy'=>$candidate['occupancy'],'model'=>(string)($batchResult['model_name']??($artifact['model_name']??'AdaBoost')),'schedule_id'=>$candidate['schedule_id']);
            }
        } else {$warnings[]='Inferensi batch M3 gagal: '.(is_array($batchResult)?($batchResult['message']??$err):$err);}
    } else {$warnings[]='Proses Python M3 tidak dapat dimulai. Periksa konfigurasi PHP proc_open dan PATH Python.';}
} elseif($candidateInputs && $modelReady && (!$python || !function_exists('proc_open'))) {$warnings[]='Python atau proc_open tidak tersedia pada PHP; prediksi M3 tidak dijalankan.';}

usort($recommendations,function($a,$b){if($a['suitability']==$b['suitability'])return strcmp($a['time'],$b['time']);return $a['suitability']<$b['suitability']?1:-1;});
$top=array_slice($recommendations,0,15);
hms_layout_header('M5 Hybrid DSS','admin','operations');
?>
<div class="hms-page-title"><div><h1>M5 — Hybrid Decision Support System</h1><div class="text-muted">Integrasi prediksi durasi AdaBoost Regression, inferensi Fuzzy Mamdani, penilaian kelayakan slot, dan rekomendasi appointment.</div></div><a class="btn btn-outline-secondary" href="operations_dashboard.php"><i class="bi bi-arrow-left me-1"></i>Kembali ke Modul Pelayanan</a></div>
<!--<div class="alert alert-info"><strong>Arsitektur penelitian:</strong> AdaBoost Regression → Predicted Service Duration → Fuzzy Mamdani → Slot Suitability → Appointment Recommendation. Modul ini bersifat baca-saja; tidak membuat atau mengubah appointment.</div>
-->
<form id="m5-filter-form" class="hms-card p-3 mb-3" method="get"><div class="row g-3 align-items-end"><div class="col-md-3"><label class="form-label">Tanggal kunjungan</label><input class="form-control" type="date" name="date" value="<?php echo m5_e($selectedDate); ?>"></div><div class="col-md-3"><label class="form-label">Poli</label><select class="form-select" name="poli_id"><option value="0">Semua poli</option><?php foreach($polis as $p){?><option value="<?php echo (int)$p['id'];?>" <?php echo $selectedPoli===(int)$p['id']?'selected':'';?>><?php echo m5_e($p['poli_name']);?></option><?php }?></select></div><div class="col-md-3"><label class="form-label">Dokter</label><select class="form-select" name="doctor_id"><option value="0">Semua dokter</option><?php foreach($doctors as $d){?><option value="<?php echo (int)$d['id'];?>" <?php echo $selectedDoctor===(int)$d['id']?'selected':'';?>><?php echo m5_e($d['doctorName']);?></option><?php }?></select></div><div class="col-md-3"><button class="btn btn-primary" type="submit"><i class="bi bi-funnel me-1"></i>Analisis slot</button> <a class="btn btn-outline-secondary" href="m5-hybrid-dss.php">Reset</a></div></div></form><div class="small text-muted mb-3">Daftar dokter mengikuti jadwal aktif pada tanggal dan poli terpilih. Antrean merupakan snapshot kunjungan aktif pada tanggal tersebut, bukan estimasi antrean untuk setiap slot masa depan.</div><script>(function(){var f=document.getElementById("m5-filter-form");if(!f)return;f.querySelectorAll("input[name=date],select[name=poli_id],select[name=doctor_id]").forEach(function(el){el.addEventListener("change",function(){f.submit();});});})();</script>
<?php if(!$modelReady){?><div class="alert alert-warning"><strong>Model M3 belum siap digunakan.</strong> Status training: <?php echo m5_e($metrics['status']??'belum ada hasil'); ?>. Jalankan ekspor dataset aktual dan <code>python tools/ml/train_m3_adaboost.py</code> setelah jumlah data valid memenuhi syarat. M5 tidak mengganti prediksi ML dengan angka buatan.</div><?php } elseif(!$python){?><div class="alert alert-warning">Python tidak terdeteksi oleh proses PHP. Pastikan Python tersedia di PATH akun web server.</div><?php } ?>
<?php if($warnings){?><div class="alert alert-warning"><?php echo m5_e(implode(' | ',array_unique($warnings)));?></div><?php } ?>
<div class="row g-3 mb-3"><div class="col-md-3"><div class="hms-card hms-stat"><div class="value"><?php echo count($unique);?></div><div class="label">Jadwal unik</div></div></div><div class="col-md-3"><div class="hms-card hms-stat"><div class="value"><?php echo $totalCandidates;?></div><div class="label">Slot kandidat diperiksa</div></div></div><div class="col-md-3"><div class="hms-card hms-stat"><div class="value"><?php echo count($recommendations);?></div><div class="label">Slot berhasil dinilai</div></div></div><div class="col-md-3"><div class="hms-card hms-stat"><div class="value fs-5"><?php echo $modelReady?m5_e($artifact['model_name']??'Model aktif'):'Belum tersedia';?></div><div class="label">Model M3 terpilih</div></div></div></div>
<div class="hms-card p-3 mb-3"><h2 class="h5">Rekomendasi appointment — <?php echo m5_e(date('d-m-Y',strtotime($selectedDate)));?></h2><p class="small text-muted">Peringkat diurutkan berdasarkan Slot Suitability tertinggi (100 − indeks tekanan Fuzzy). Rekomendasi ini merupakan dukungan keputusan, bukan konfirmasi booking.</p>
<?php if(!$recommendations){?><div class="alert alert-secondary mb-0"><?php echo $modelReady?'Tidak ada slot yang dapat dinilai. Periksa jadwal aktif, kuota, dan kesesuaian poli/dokter.':'Belum ada rekomendasi karena model M3 belum siap atau prediksi tidak dapat dijalankan.';?></div><?php }else{?><div class="table-responsive"><table class="table table-striped align-middle"><thead><tr><th>Rank</th><th>Waktu</th><th>Poli / Dokter</th><th>Prediksi durasi</th><th>Queue</th><th>Kuota tersisa</th><th>Indeks Fuzzy</th><th>Slot Suitability</th><th>Keputusan</th></tr></thead><tbody><?php foreach($top as $i=>$r){$decision=$r['suitability']>=65?'Direkomendasikan':($r['suitability']>=40?'Alternatif':'Kurang sesuai');?><tr><td><?php echo $i+1;?></td><td><strong><?php echo m5_e($r['time']);?></strong></td><td><?php echo m5_e($r['poli']);?><div class="small text-muted"><?php echo m5_e($r['doctor']);?></div></td><td><?php echo number_format($r['predicted'],1,',','.');?> menit<div class="small text-muted"><?php echo m5_e($r['model']);?></div></td><td><?php echo (int)$r['queue'];?></td><td><?php echo (int)$r['free'];?> / <?php echo (int)$r['quota'];?></td><td><?php echo m5_e($r['pressure']);?></td><td><strong><?php echo number_format($r['suitability'],1,',','.');?> / 100</strong></td><td><span class="badge text-bg-<?php echo $r['suitability']>=65?'success':($r['suitability']>=40?'warning':'secondary');?>"><?php echo $decision;?></span></td></tr><?php }?></tbody></table></div><?php }?></div>
<?php if($recommendations){
  $chartRows=array_slice($recommendations,0,10);
  $maxSuit=100; $maxPred=1; foreach($chartRows as $cr){$maxPred=max($maxPred,(float)$cr['predicted']);}
?>
<style>
.m5-chart-row{display:grid;grid-template-columns:100px minmax(100px,1fr) 85px;gap:10px;align-items:center;margin:.65rem 0;font-size:.92rem}
.m5-chart-label{font-weight:600;white-space:nowrap}.m5-chart-track{height:22px;background:#edf2f7;border-radius:5px;overflow:hidden}.m5-chart-bar{height:100%;min-width:2px;border-radius:5px;background:#3498db}.m5-chart-bar.duration{background:#20a486}.m5-chart-bar.capacity{background:#e5a23c}.m5-chart-value{text-align:right;font-variant-numeric:tabular-nums}.m5-chart-note{font-size:.85rem;color:#6c757d}
@media(max-width:700px){.m5-chart-row{grid-template-columns:75px minmax(70px,1fr) 65px;gap:6px;font-size:.8rem}}
</style>
<div class="row g-3 mb-3">
 <div class="col-lg-12"><div class="hms-card p-3"><h2 class="h5">Visualisasi M5 — Ranking Slot Suitability</h2><p class="m5-chart-note">10 kandidat teratas (atau seluruh kandidat bila jumlahnya lebih sedikit); skor aktual M5, skala 0–100.</p>
 <?php foreach($chartRows as $i=>$cr){$w=max(0,min(100,(float)$cr['suitability']));?><div class="m5-chart-row"><div class="m5-chart-label"><?php echo m5_e($cr['time']);?></div><div class="m5-chart-track"><div class="m5-chart-bar" style="width:<?php echo number_format($w,2,'.','');?>%"></div></div><div class="m5-chart-value"><?php echo number_format($cr['suitability'],1,',','.');?> / 100</div></div><?php }?></div></div>
 <div class="col-lg-6"><div class="hms-card p-3"><h2 class="h5">Visualisasi — Prediksi durasi pelayanan</h2><p class="m5-chart-note">Prediksi AdaBoost pada kandidat teratas; bar dinormalisasi terhadap durasi prediksi tertinggi pada grafik ini.</p>
 <?php foreach($chartRows as $cr){$w=max(0,min(100,((float)$cr['predicted']/$maxPred)*100));?><div class="m5-chart-row"><div class="m5-chart-label"><?php echo m5_e($cr['time']);?></div><div class="m5-chart-track"><div class="m5-chart-bar duration" style="width:<?php echo number_format($w,2,'.','');?>%"></div></div><div class="m5-chart-value"><?php echo number_format($cr['predicted'],1,',','.');?> menit</div></div><?php }?></div></div>
 <div class="col-lg-6"><div class="hms-card p-3"><h2 class="h5">Visualisasi — Pemakaian kapasitas slot</h2><p class="m5-chart-note">Terisi dan sisa kuota per kandidat; merupakan snapshot kuota jadwal, bukan simulasi booking masa depan.</p>
 <?php foreach($chartRows as $cr){$occ=$cr['quota']>0?max(0,min(100,((float)$cr['booked']/$cr['quota'])*100)):100;$freeW=$cr['quota']>0?max(0,min(100,((float)$cr['free']/$cr['quota'])*100)):0;?><div class="m5-chart-row"><div class="m5-chart-label"><?php echo m5_e($cr['time']);?></div><div class="m5-chart-track" title="Terisi <?php echo (int)$cr['booked'];?>; tersedia <?php echo (int)$cr['free'];?>"><div class="m5-chart-bar capacity" style="width:<?php echo number_format($occ,2,'.','');?>%"></div></div><div class="m5-chart-value"><?php echo (int)$cr['booked'];?>/<?php echo (int)$cr['quota'];?></div></div><?php }?><div class="m5-chart-note">Bar menunjukkan persentase kuota terisi; angka menunjukkan jumlah terisi dibanding kuota.</div></div></div>
</div>
<?php }?>
<div class="hms-card p-3"><h2 class="h5">Metode dan batasan interpretasi</h2><ol class="mb-2"><li><strong>AdaBoost Regression:</strong> M5 memakai model AdaBoost Regression yang dilatih pada seluruh data valid. Hasil benchmark M3 (Linear Regression, Random Forest, AdaBoost) tetap ditampilkan terpisah dan pemenangnya ditentukan oleh MAE data uji.</li><li><strong>Predicted Service Duration:</strong> diprediksi per kandidat slot menggunakan poli, dokter, sumber ONLINE, jam, hari, bulan, snapshot antrean berjalan, dan durasi slot. Snapshot antrean tidak dimodelkan sebagai antrean masa depan per-slot.</li><li><strong>Fuzzy Mamdani:</strong> memakai enam input dan basis aturan 3⁶ = 729 aturan yang sama dengan M4. Indeks tekanan lebih rendah menghasilkan kesesuaian slot lebih tinggi.</li><li><strong>Slot Suitability:</strong> dihitung sebagai 100 dikurangi indeks tekanan Fuzzy.</li><li><strong>Appointment Recommendation:</strong> mengurutkan kandidat slot dengan nilai kesesuaian tertinggi.</li></ol><div class="small text-muted">Catatan: skor dan ambang rekomendasi adalah parameter operasional awal, perlu validasi pakar/dokter dan evaluasi historis. Sistem belum melakukan booking otomatis; konfirmasi tetap melalui alur appointment resmi.</div></div>
<?php hms_layout_footer(); ?>
