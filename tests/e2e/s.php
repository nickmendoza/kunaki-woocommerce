<?php
// Runs inside WP-CLI in the disposable container. Args via env SCEN.
function t($n,$ok,$x=''){ echo ($ok?'PASS':'FAIL')." [".(\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()?'hpos':'legacy')."] $n".($ok?'':"  -- ".print_r($x,true))."\n"; }
// $kunaki_line=false builds what an order placed with the plugin inactive looks like: another shipping method, no Kunaki choice.
function mk($pid,$vid=0,$status=null,$kunaki_line=true){ $o=wc_create_order(); $p=wc_get_product($vid?:$pid); $o->add_product($p,1);
 $o->set_shipping_first_name('A');$o->set_shipping_last_name('B');$o->set_shipping_address_1('1 St');$o->set_shipping_city('NYC');$o->set_shipping_state('NY');$o->set_shipping_postcode('10001');$o->set_shipping_country('US');
 $s=new WC_Order_Item_Shipping(); if($kunaki_line){ $s->set_method_id('kunaki_shipping'); $s->set_method_title('USPS'); $s->add_meta_data('kunaki_shipping_description','USPS First Class Mail'); } else { $s->set_method_id('flat_rate'); $s->set_method_title('Flat rate'); } $o->add_item($s); $o->save(); if($status){$o->set_status($status);$o->save();} return $o->get_id(); }
// An order with [product id => quantity] lines. Returns [order id, [product id => order item id]].
function mkq($lines,$status=null,$kunaki_line=true){ $o=wc_create_order(); $it=[]; foreach($lines as $pid=>$q){ $it[$pid]=$o->add_product(wc_get_product($pid),$q); }
 $o->set_shipping_first_name('A');$o->set_shipping_last_name('B');$o->set_shipping_address_1('1 St');$o->set_shipping_city('NYC');$o->set_shipping_state('NY');$o->set_shipping_postcode('10001');$o->set_shipping_country('US');
 $s=new WC_Order_Item_Shipping(); if($kunaki_line){ $s->set_method_id('kunaki_shipping'); $s->set_method_title('USPS'); $s->add_meta_data('kunaki_shipping_description','USPS First Class Mail'); } else { $s->set_method_id('flat_rate'); $s->set_method_title('Flat rate'); } $o->add_item($s);
 $o->calculate_totals(); $o->save(); if($status){$o->set_status($status);$o->save();} return [$o->get_id(),$it]; }
// Refund $qty of one line, the way the admin's refund box does. Returns the refund, or a WP_Error.
function refund_line($order_id,$item_id,$qty){ $o=wc_get_order($order_id); $i=$o->get_item($item_id); $amt=round((float)$i->get_total()/$i->get_quantity()*$qty,2); return wc_create_refund(['order_id'=>$order_id,'amount'=>$amt,'line_items'=>[$item_id=>['qty'=>$qty,'refund_total'=>$amt]]]); }
function run_queue(){ $n=0; foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','group'=>'kunaki-woocommerce','status'=>'pending','per_page'=>-1],'ids') as $id){ ActionScheduler::runner()->process_action($id,'stage'); $n++; } return $n; }
function log_has($s){ foreach(get_option('mock_kunaki_log',[]) as $b) if(strpos($b,$s)!==false) return true; return false; }
// Runs $code in a second process, killed with SIGKILL as it writes the order meta $key (quoted, as it is in the query):
// an INSERT, or an UPDATE of a row the order has already.
// By default that is the write that marks an order sent: after the Kunaki order ID is saved, before "sent" is. The quotes
// keep it from matching '_kunaki_submitted_at', or the backup sent record '_kunaki_submitted_{id}' in wp_options.
// "'_kunaki_all_items'" is the first meta a send writes once Kunaki has answered with an ID, on an order with none of
// what a send saves yet, so a kill there leaves nothing of that answer on the order: only its backup sent record holds it.
function kill_at_sent($code,$key="'_kunaki_submitted'"){
 $f=<<<'F'
add_filter('query',function($q){ if(preg_match('/^\s*(INSERT|UPDATE)/i',$q)&&(false!==strpos($q,'postmeta')||false!==strpos($q,'wc_orders_meta'))&&false!==strpos($q,KILL_KEY)) posix_kill(getmypid(),9); return $q; });
F;
 $f='define("KILL_KEY",'.var_export($key,true).'); '.$f;
 return trim((string)shell_exec('wp --path=/var/www/html eval '.escapeshellarg($f.' '.$code.' echo "not killed";').' 2>&1')); }
// The probe_* scenarios: the circuit breaker, its probe lookup and the alerts it sends, run over 15-minute ticks.
// probe_setup() sets aside the long-break option and the alert options, cancels what is waiting, and keeps every email
// to ops@example.com in $GLOBALS['mails']. probe_restore() puts it all back.
function probe_setup($outage_reported){ global $wpdb;
 $saved=['gap'=>get_option('kunaki_wc_catch_up_last_gap')]; delete_option('kunaki_wc_catch_up_last_gap');
 foreach(['kunaki_wc_alerts_enabled','kunaki_wc_alert_email_enabled','kunaki_wc_alert_email_address','kunaki_wc_alert_slack_enabled'] as $o) $saved[$o]=get_option($o);
 update_option('kunaki_wc_alerts_enabled','yes'); update_option('kunaki_wc_alert_email_enabled','yes'); update_option('kunaki_wc_alert_email_address','ops@example.com'); update_option('kunaki_wc_alert_slack_enabled','no');
 foreach(wc_get_orders(['status'=>['processing','on-hold'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 $wpdb->query("DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE status='pending' AND hook IN ('kunaki_wc_send_alert','kunaki_wc_submit_order')");
 $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name=%s",Kunaki_Alerts::OUTAGE_FLAG));
 // An outage already reported: the outage email went out, and the flag that says so is set.
 if($outage_reported) $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')",Kunaki_Alerts::OUTAGE_FLAG,(string)(time()-900)));
 delete_option('kunaki_wc_circuit_breaker'); delete_option('mock_kunaki_log'); update_option('mock_kunaki_mode','ok');
 $GLOBALS['mails']=[]; add_filter('pre_wp_mail',function($r,$a){ if('ops@example.com'===($a['to']??'')) $GLOBALS['mails'][]=$a['subject']; return true; },10,2);
 return $saved; }
function probe_restore($saved,$orders){ global $wpdb;
 foreach($orders as $id) probe_fresh($id)->update_status('cancelled');
 foreach($saved as $o=>$v){ if('gap'===$o) continue; if(false===$v) delete_option($o); else update_option($o,$v); }
 if(false!==$saved['gap']) update_option('kunaki_wc_catch_up_last_gap',$saved['gap'],false);
 $wpdb->query("DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE status='pending' AND hook IN ('kunaki_wc_send_alert','kunaki_wc_submit_order')");
 $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name=%s",Kunaki_Alerts::OUTAGE_FLAG));
 delete_option('kunaki_wc_circuit_breaker'); update_option('mock_kunaki_mode','ok'); }
function probe_fresh($id){ WC_Cache_Helper::invalidate_cache_group('orders'); clean_post_cache($id); wp_cache_flush(); return wc_get_order($id); }
// A Processing order, its queued send cancelled unless $queued. With $failed, retrying: one attempt used, failed 2 hours ago.
// Orders are made a second apart: the retry cron sends the oldest first, and HPOS breaks a same-second tie its own way.
function probe_order($ids,$addr,$failed='mock outage',$queued=false){ sleep(1); $o=wc_create_order(); $o->add_product(wc_get_product($ids['disc']),1);
 $o->set_shipping_first_name('A');$o->set_shipping_last_name('B');$o->set_shipping_address_1($addr);$o->set_shipping_city('NYC');$o->set_shipping_state('NY');$o->set_shipping_postcode('10001');$o->set_shipping_country('US');
 $s=new WC_Order_Item_Shipping(); $s->set_method_id('kunaki_shipping'); $s->set_method_title('USPS'); $s->add_meta_data('kunaki_shipping_description','USPS First Class Mail'); $o->add_item($s); $o->save(); $o->set_status('processing'); $o->save();
 if(!$queued){ foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $a) ActionScheduler::store()->cancel_action($a); }
 if($failed){ $o=wc_get_order($o->get_id()); $o->update_meta_data('_kunaki_fulfillment_error',$failed); $o->update_meta_data('_kunaki_fulfillment_attempts',1); $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',time()-7200)); $o->save(); }
 return $o->get_id(); }
// Requests the mock logged whose body starts with $prefix, and contains $has if given. Read from the database: the
// mock writes its log with update_option(), whose cache a delete_option() in this process can leave stale.
function probe_requests($prefix,$has=''){ global $wpdb; $log=maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='mock_kunaki_log'"));
 return count(array_filter((array)$log,fn($b)=>0===strpos($b,$prefix)&&(''===$has||false!==strpos($b,$has)))); }
// $d seconds pass for everything the plugin dates: the breaker, each order's failure time, the outage flag, and the
// scheduled alerts. Nothing runs.
function probe_shift($orders,$d=900){ global $wpdb;
 $s=json_decode((string)get_option('kunaki_wc_circuit_breaker'),true);
 if(is_array($s)){ foreach(['opened_at','last_failure_at','probe_at'] as $k) if(!empty($s[$k])) $s[$k]-=$d; update_option('kunaki_wc_circuit_breaker',wp_json_encode($s),false); }
 foreach($orders as $id){ $o=probe_fresh($id); $f=$o->get_meta('_kunaki_fulfillment_failed_at'); if($f){ $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',strtotime($f)-$d)); $o->save_meta_data(); } }
 $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=option_value-%d WHERE option_name=%s",$d,Kunaki_Alerts::OUTAGE_FLAG));
 $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}actionscheduler_actions SET scheduled_date_gmt=scheduled_date_gmt - INTERVAL %d SECOND, scheduled_date_local=scheduled_date_local - INTERVAL %d SECOND WHERE status='pending' AND hook='kunaki_wc_send_alert'",$d,$d));
 wp_cache_flush(); }
// 15 minutes pass. Then the alerts that are due run, the two crons run, and the alerts they queued that are due run.
function probe_tick($orders){ probe_shift($orders); probe_alerts(); do_action('kunaki_wc_sync_order_status'); do_action('kunaki_wc_retry_failed_orders'); probe_alerts(); }
function probe_alerts(){ foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_send_alert','status'=>'pending','date'=>gmdate('Y-m-d H:i:s'),'date_compare'=>'<=','per_page'=>-1],'ids') as $a) ActionScheduler::runner()->process_action($a,'stage'); }
// Whether a recovery check is waiting to run.
function probe_recovery_queued(){ foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_send_alert','status'=>'pending','per_page'=>-1]) as $a) if(Kunaki_Alerts::EVENT_CIRCUIT_CLOSED===($a->get_args()[0]??'')) return true; return false; }
function probe_mails($has){ return count(array_filter($GLOBALS['mails'],fn($x)=>false!==strpos($x,$has))); }
$ids=get_option('stage_ids');
switch(getenv('SCEN')){
case 'queue':
 update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker'); delete_option('mock_kunaki_log');
 $t0=microtime(true); $id=mk($ids['disc'],0,'processing'); 
 t('no Kunaki call happens during the status change', !log_has('<Order>'), get_option('mock_kunaki_log'));
 t('submission is queued in Action Scheduler', (bool)as_next_scheduled_action('kunaki_wc_submit_order',['order_id'=>$id],'kunaki-woocommerce'));
 run_queue(); $o=wc_get_order($id);
 t('queued job submits order to Kunaki', 'yes'===$o->get_meta('_kunaki_submitted') && $o->get_meta('_kunaki_order_id'), $o->get_meta_data());
 t('address hash stored', ''!==$o->get_meta('_kunaki_address_hash'));
 t('Country sent as Kunaki spelling', log_has('<Country>United States</Country>'));
 t('the saved password is sent to Kunaki decrypted', log_has('<Password>S3cret-Stage-Pw!</Password>'), get_option('mock_kunaki_log'));
 $o->set_status('cancelled'); $o->save(); $notes=wc_get_order_notes(['order_id'=>$id]); t('cancel after submission adds warning note', (bool)array_filter($notes,fn($n)=>stripos($n->content,'kunaki')!==false&&stripos($n->content,$o->get_meta('_kunaki_order_id'))!==false));
 delete_option('mock_kunaki_log'); $id2=mk($ids['disc'],0,'processing'); $o2=wc_get_order($id2); $o2->set_status('cancelled'); $o2->save(); run_queue();
 t('order cancelled while queued is NOT sent', !log_has('<Order>'), get_option('mock_kunaki_log'));
 break;
case 'variation':
 delete_option('mock_kunaki_log'); $o=mk($ids['album'],$ids['var']['DVD'],'processing'); run_queue();
 t('variation submits its own Kunaki ID', log_has('PXVARDVD01') && !log_has('PXVARCD001'), get_option('mock_kunaki_log'));
 delete_option('mock_kunaki_log'); $o=mk($ids['album'],$ids['var']['Sticker'],'processing'); run_queue();
 t('variation without ID (and parent without ID) is not sent', !log_has('<Order>'));
 update_post_meta($ids['album'],'_kunaki_product_id','PXPARENT01'); delete_option('mock_kunaki_log'); $o=mk($ids['album'],$ids['var']['Sticker'],'processing'); run_queue();
 t('variation without ID inherits parent ID', log_has('PXPARENT01'), get_option('mock_kunaki_log')); delete_post_meta($ids['album'],'_kunaki_product_id');
 break;
case 'park':
 delete_option('mock_kunaki_log'); $id=mk($ids['disc'],0,'processing'); update_option('stage_parked',$id);
 $sub=mk($ids['disc'],0,'processing'); run_queue();
 $id=mk($ids['disc'],0,'processing'); update_option('stage_parked',$id); echo "queued $id\n";
 break;
case 'park2':
 $id=get_option('stage_parked'); $o=wc_get_order($id);
 t('deactivation records failure on queued order', ''!==(string)$o->get_meta('_kunaki_fulfillment_error'), $o->get_meta_data());
 t('deactivation does not use a retry attempt', ''===(string)$o->get_meta('_kunaki_fulfillment_attempts'));
 global $wpdb; $tb=$wpdb->prefix.'actionscheduler_actions'; $st=$wpdb->get_col($wpdb->prepare("SELECT status FROM $tb WHERE hook='kunaki_wc_submit_order' AND args=%s",wp_json_encode(['order_id'=>(int)$id]))); t('no pending job left behind', $st && !array_intersect(['pending','in-progress'],$st), $st);
 break;
case 'park3':
 $id=get_option('stage_parked'); do_action('kunaki_wc_retry_failed_orders'); $o=wc_get_order($id);
 t('order sent by retry cron after reactivation', 'yes'===$o->get_meta('_kunaki_submitted'), $o->get_meta_data());
 t('failure cleared after retry', ''===(string)$o->get_meta('_kunaki_fulfillment_error'));
 break;
case 'sync':
 foreach(wc_get_orders(['status'=>'processing','limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 delete_option('kunaki_wc_circuit_breaker'); update_option('mock_kunaki_status','PROCESSING');
 $mk=function($st,$note=false) use($ids){ $id=mk($ids['disc']); $o=wc_get_order($id); $o->set_status('processing'); $o->save(); foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $a) ActionScheduler::store()->cancel_action($a); $o=wc_get_order($id); $o->update_meta_data('_kunaki_order_id','K'.$id); $o->update_meta_data('_kunaki_submitted','yes'); if($st) $o->update_meta_data('_kunaki_order_status',$st); if($note) $o->update_meta_data('_kunaki_sync_note_pending',wp_json_encode([['text'=>'n','is_customer'=>false]])); $o->save(); return $id; };
 $new=$mk(''); $proc=$mk('PENDING'); $ship=$mk('SHIPPED'); $note=$mk('SHIPPED',true);
 $s=new Kunaki_Order_Status_Sync(); $p=$s->get_pending_order_ids();
 t('order with no status yet is polled', in_array($new,$p)); t('in-progress order is polled', in_array($proc,$p));
 t('shipped order excluded', !in_array($ship,$p),$p); t('shipped order with pending note included', in_array($note,$p),$p);
 sort($p); $e=[$new,$proc,$note]; sort($e); t('nothing else in the list', $p===$e, compact('p','e'));
 delete_option('mock_kunaki_log'); $r=$s->sync_all_pending_orders();
 t('return counts: 3 checked, 2 changed (new + PENDING)', $r===['checked'=>3,'updated'=>2],$r);
 $sh=0; foreach(get_option('mock_kunaki_log',[]) as $b) if(strpos($b,'K'.$ship)!==false) $sh++; t('no API call for the shipped order',0===$sh);
 break;
case 'sync_notes':
 // A status sync killed inside save(), as WooCommerce runs the status change it saved: a shipped all-disc order is
 // Completed by then, a declined one On hold, with the notes the sync was about to add left pending. The next sync
 // must add them: neither order is Processing any more.
 global $wpdb;
 foreach(wc_get_orders(['status'=>['processing','on-hold'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 delete_option('kunaki_wc_circuit_breaker'); update_option('mock_kunaki_mode','ok'); update_option('mock_kunaki_tracking',['type'=>'USPS','id'=>'9400111']);
 $fresh=function($id){ WC_Cache_Helper::invalidate_cache_group('orders'); clean_post_cache($id); wp_cache_flush(); return wc_get_order($id); };
 $notes=function($id,$type=''){ return implode(' | ',array_map(fn($n)=>$n->content,wc_get_order_notes(array_filter(['order_id'=>$id,'type'=>$type])))); };
 $GLOBALS['mails']=[]; add_filter('pre_wp_mail',function($r,$a){ $GLOBALS['mails'][]=$a; return true; },10,2);
 foreach(['SHIPPED'=>'completed','DECLINED'=>'on-hold'] as $kstatus=>$wcstatus){
  update_option('mock_kunaki_status',$kstatus);
  $id=mk($ids['disc'],0,'processing'); foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $a) ActionScheduler::store()->cancel_action($a);
  $o=wc_get_order($id); $o->set_billing_email('cust@example.test'); foreach(['_kunaki_submitted'=>'yes','_kunaki_order_id'=>'K'.$id,'_kunaki_all_items'=>'yes','_kunaki_order_status'=>'PROCESSING'] as $k=>$v) $o->update_meta_data($k,$v); $o->save();
  $out=trim((string)shell_exec('wp --path=/var/www/html eval '.escapeshellarg("add_action('woocommerce_order_status_{$wcstatus}',function(){ posix_kill(getmypid(),9); },1); add_filter('pre_wp_mail','__return_true'); (new Kunaki_Order_Status_Sync())->sync_all_pending_orders(); echo 'not killed';").' 2>&1'));
  $o=$fresh($id);
  t("sync notes: $kstatus: a sync killed inside its save leaves the order {$wcstatus}, with its notes pending", false===strpos($out,'not killed') && $wcstatus===$o->get_status() && ''!==$o->get_meta('_kunaki_sync_note_pending'), [$out,$o->get_status()]);
  $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\\\_kunaki\\\\_sync\\\\_lock\\\\_%'");
  $GLOBALS['mails']=[]; delete_option('mock_kunaki_log'); $s=new Kunaki_Order_Status_Sync(); $p=$s->get_pending_order_ids(); $r=$s->sync_all_pending_orders(); $o=$fresh($id);
  $asked=count(array_filter((array)get_option('mock_kunaki_log',[]),fn($b)=>false!==strpos($b,'K'.$id)));
  if('SHIPPED'===$kstatus){
   $to_customer=array_values(array_filter($GLOBALS['mails'],fn($m)=>in_array('cust@example.test',(array)$m['to'],true)));
   t('sync notes: SHIPPED: the next sync adds the tracking note for the customer and emails it, without asking Kunaki', in_array($id,$p,true) && false!==strpos($notes($id,'customer'),'9400111') && 1===count($to_customer) && false!==strpos((string)$to_customer[0]['message'],'9400111') && ''===$o->get_meta('_kunaki_sync_note_pending') && 'completed'===$o->get_status() && 0===$asked, [$p,$r,$notes($id),count($to_customer),$asked]);
  } else {
   t('sync notes: DECLINED: the next sync adds the admin note, without asking Kunaki', in_array($id,$p,true) && false!==strpos($notes($id,'internal'),'Kunaki order was DECLINED') && ''===$o->get_meta('_kunaki_sync_note_pending') && 'on-hold'===$o->get_status() && 0===$asked, [$p,$r,$notes($id),$asked]);
  }
  $r=$s->sync_all_pending_orders();
  t("sync notes: $kstatus: the sync after that leaves the order alone", !in_array($id,$s->get_pending_order_ids(),true), $r);
  $fresh($id)->update_status('cancelled');
 }
 update_option('mock_kunaki_status','PROCESSING'); delete_option('mock_kunaki_tracking');
 break;
case 'tracking_text':
 // What the customer is emailed when Kunaki reports a shipped order. A tracking code that isn't one stays out of
 // the email, with its carrier. A carrier that isn't plain stays out on its own. The admin is told where to find them.
 foreach(wc_get_orders(['status'=>'processing','limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 delete_option('kunaki_wc_circuit_breaker'); update_option('mock_kunaki_mode','ok'); update_option('mock_kunaki_status','SHIPPED');
 $GLOBALS['mails']=[]; add_filter('pre_wp_mail',function($r,$a){ $GLOBALS['mails'][]=$a; return true; },10,2);
 // Ships one order with the given tracking. Returns the order ID, the email that carries the shipping note, and every email sent.
 $ship=function($type,$tid) use($ids){ update_option('mock_kunaki_tracking',['type'=>$type,'id'=>$tid]);
  $id=mk($ids['disc']); $o=wc_get_order($id); $o->set_billing_email('shopper@example.test'); $o->set_status('processing'); $o->save(); foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $a) ActionScheduler::store()->cancel_action($a);
  $o=wc_get_order($id); $o->update_meta_data('_kunaki_order_id','K'.$id); $o->update_meta_data('_kunaki_submitted','yes'); $o->update_meta_data('_kunaki_all_items','yes'); $o->save();
  $GLOBALS['mails']=[]; (new Kunaki_Order_Status_Sync())->sync_all_pending_orders();
  $note=''; $all=''; foreach($GLOBALS['mails'] as $m){ $b=(string)$m['message']; $all.=$b; if(false!==strpos($b,'Kunaki order shipped')) $note=$b; }
  return [$id,$note,$all]; };
 $shown=function($body){ $at=strpos($body,'Kunaki order shipped'); return false===$at?'(no shipping note in any email)':trim(preg_replace('/\s+/',' ',substr($body,$at,260))); };
 // The tracking line of the order's Kunaki Fulfillment box, as the order screen prints it.
 $box=function($id){ ob_start(); do_action('woocommerce_admin_order_data_after_shipping_address',wc_get_order($id)); return preg_match('~<strong>Tracking:</strong>.*?</p>~s',ob_get_clean(),$m)?$m[0]:'(no tracking line)'; };
 $admin_notes=function($id){ return implode("\n",array_map(fn($n)=>$n->content,wc_get_order_notes(['order_id'=>$id,'type'=>'internal']))); };
 // What the admin is told: the tracking code was held back, or only the carrier's name was.
 $held='were not a carrier name and a tracking code'; $sent='The tracking code is in that note';
 // 1. Markup and a web address.
 [$id,$note,$all]=$ship('USPS<img src=x onerror=alert(1)>','9400<script>alert(2)</script> https://evil.example/track'); $o=wc_get_order($id);
 echo "EMAIL [markup] ".$shown($note)."\n";
 t('markup: the customer is still emailed that the order shipped',false!==strpos($note,'Kunaki order shipped'),array_column($GLOBALS['mails'],'subject'));
 t('markup: nothing Kunaki sent is in any email as markup or a link',false===strpos($all,'onerror')&&false===strpos($all,'alert(')&&false===strpos($all,'evil.example'),$shown($note));
 t('markup: the email says no tracking number is available',false!==strpos($note,'No tracking number available'),$shown($note));
 t('markup: the order is completed','completed'===$o->get_status(),$o->get_status());
 t('markup: the tracking details are kept on the order as plain text',false!==strpos((string)$o->get_meta('_kunaki_tracking_id'),'9400')&&false===strpos($o->get_meta('_kunaki_tracking_type').$o->get_meta('_kunaki_tracking_id'),'<'),[$o->get_meta('_kunaki_tracking_type'),$o->get_meta('_kunaki_tracking_id')]);
 t('markup: an order note tells the admin they were left out, the code too',false!==strpos($admin_notes($id),$held)&&false===strpos($admin_notes($id),$sent),$admin_notes($id));
 // 2. A web address alone. WooCommerce makes a link of one in the email.
 [$id,$note,$all]=$ship('UPS','https://evil.example/track'); $o=wc_get_order($id);
 echo "EMAIL [address] ".$shown($note)."\n";
 t('address: no link to it in any email',false!==strpos($note,'Kunaki order shipped')&&false===strpos($all,'evil.example'),$shown($note));
 t('address: an order note tells the admin it was left out',false!==strpos($admin_notes($id),$held)&&false===strpos($admin_notes($id),$sent),$admin_notes($id));
 t('address: it is kept on the order','https://evil.example/track'===(string)$o->get_meta('_kunaki_tracking_id'),$o->get_meta('_kunaki_tracking_id'));
 // 3. A carrier and a tracking code, as Kunaki documents them: emailed as before.
 [$id,$note,$all]=$ship('UPS','1Z999AA10123456784'); $o=wc_get_order($id);
 echo "EMAIL [code] ".$shown($note)."\n";
 t('code: the carrier and tracking code are in the email',false!==strpos($note,'Carrier: UPS, Tracking: 1Z999AA10123456784'),$shown($note));
 t('code: no note about leaving anything out',false===strpos($admin_notes($id),'left out of'),$admin_notes($id));
 echo "BOX [code] ".$box($id)."\n";
 t('code: the order box shows the carrier and the code','<strong>Tracking:</strong> UPS &ndash; 1Z999AA10123456784</p>'===$box($id),$box($id));
 // 4. A carrier's name with dots in it, and a tracking code: the code is emailed without the name.
 [$id,$note,$all]=$ship('U.S. Postal Service','9400111899223100001234'); $o=wc_get_order($id);
 echo "EMAIL [carrier] ".$shown($note)."\n";
 t('carrier: the tracking code is in the email',false!==strpos($note,'Kunaki order shipped! Tracking: 9400111899223100001234'),$shown($note));
 t('carrier: its name is in no email',false!==strpos($note,'Kunaki order shipped')&&false===strpos($all,'U.S. Postal'),$shown($note));
 t('carrier: an order note tells the admin the name was left out and the code was not',false!==strpos($admin_notes($id),$sent)&&false===strpos($admin_notes($id),$held),$admin_notes($id));
 t('carrier: the name is kept on the order','U.S. Postal Service'===(string)$o->get_meta('_kunaki_tracking_type'),$o->get_meta('_kunaki_tracking_type'));
 // 5. A tracking code and no carrier: the code is emailed on its own, and nothing was left out. Kunaki documents
 // 'NA' for no trackable carrier.
 foreach(['no carrier'=>'','carrier NA'=>'NA'] as $name=>$none){
  [$id,$note,$all]=$ship($none,'9400111899223100001234');
  echo "EMAIL [$name] ".$shown($note)."\nBOX [$name] ".$box($id)."\n";
  t("$name: the tracking code is in the email on its own",false!==strpos($note,'Kunaki order shipped! Tracking: 9400111899223100001234'),$shown($note));
  t("$name: no note about leaving anything out",false===strpos($admin_notes($id),'left out of'),$admin_notes($id));
  t("$name: the order box shows the code on its own",'<strong>Tracking:</strong> 9400111899223100001234</p>'===$box($id),$box($id));
 }
 delete_option('mock_kunaki_tracking'); update_option('mock_kunaki_status','PROCESSING');
 break;
case 'queries':
 foreach(wc_get_orders(['status'=>['processing','on-hold'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 delete_option('kunaki_wc_circuit_breaker'); delete_transient('kunaki_dashboard_counts'); update_option('mock_kunaki_mode','ok');
 $mk=function($status,$meta) use($ids){ $id=mk($ids['disc']); $o=wc_get_order($id); $o->set_status($status); $o->save(); foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $a) ActionScheduler::store()->cancel_action($a); $o=wc_get_order($id); foreach($meta as $k=>$v) $o->update_meta_data($k,$v); $o->save(); return $id; };
 $idle=$mk('processing',[]); $sub=$mk('processing',['_kunaki_submitted'=>'yes','_kunaki_order_id'=>'K1','_kunaki_order_status'=>'PROCESSING']); $shipped=$mk('processing',['_kunaki_submitted'=>'yes','_kunaki_order_id'=>'K2','_kunaki_order_status'=>'SHIPPED']);
 $err=$mk('processing',['_kunaki_fulfillment_error'=>'boom','_kunaki_fulfillment_attempts'=>0]); $ex=$mk('processing',['_kunaki_fulfillment_exhausted'=>'yes','_kunaki_fulfillment_last_error'=>'gone']); $dec=$mk('on-hold',['_kunaki_submitted'=>'yes','_kunaki_order_id'=>'K3','_kunaki_order_status'=>'DECLINED']);
 $w=new Kunaki_Dashboard_Widget(); $r=new ReflectionMethod($w,'query_counts'); if(PHP_VERSION_ID<80100)$r->setAccessible(true); $c=$r->invoke($w);
 t('dashboard counts exact', $c===['fulfilling'=>1,'action_needed'=>2,'retrying'=>1,'ready_to_complete'=>1], $c);
 $f=array_map(fn($o)=>$o->get_id(),(new Kunaki_Retry_Queue())->get_failed_orders()); sort($f); $e=[$err,$ex,$dec]; sort($e); t('failures page lists exactly the failed orders',$f===$e,compact('f','e'));
 delete_option('mock_kunaki_log'); do_action('kunaki_wc_retry_failed_orders'); $o=wc_get_order($idle); t('retry cron ignores a healthy order',''===(string)$o->get_meta('_kunaki_submitted'),$o->get_meta_data());
 $o=wc_get_order($err); t('retry cron submits the failed order','yes'===$o->get_meta('_kunaki_submitted'),$o->get_meta_data());
 // Estimator: old store with many unrelated orders must still find shipped ones.
 $st=new Kunaki_Delivery_Estimator(); $m=new ReflectionMethod($st,'compute_manufacturing_stats'); if(PHP_VERSION_ID<80100)$m->setAccessible(true); for($i=0;$i<Kunaki_Delivery_Estimator::MIN_SAMPLE_SIZE;$i++){ $mk('completed',['_kunaki_submitted_at'=>gmdate('c',time()-3*DAY_IN_SECONDS),'_kunaki_shipped_at'=>gmdate('c',time()-DAY_IN_SECONDS)]); } $v=$m->invoke($st); t('estimator computes from shipped orders',is_array($v)&&$v['sample_size']>=Kunaki_Delivery_Estimator::MIN_SAMPLE_SIZE,$v);
 break;
case 'misc':
 t('TR -> Turkey', 'Turkey'===Kunaki_API_Client::get_country_name('TR')); t('VA -> Vatican City','Vatican City'===Kunaki_API_Client::get_country_name('VA'));
 t('GB strips code','United Kingdom'===Kunaki_API_Client::get_country_name('GB')); t('US strips code','United States'===Kunaki_API_Client::get_country_name('US'));
 // Kunaki's list, verbatim from https://kunaki.com/XMLService.htm. Every supported code must be sent with one of these names.
 $kunaki=['Australia','Austria','Belgium','Bulgaria','Canada','China','Cyprus','Czech Republic','Denmark','Estonia','Finland','France','Germany','Gibraltar','Greenland','Hong Kong','Hungary','Iceland','Ireland','Italy','Japan','Latvia','Liechtenstein','Lithuania','Luxembourg','Mexico','Netherlands','New Zealand','Norway','Poland','Portugal','Romania','Singapore','Slovakia','Slovenia','Spain','Sweden','Switzerland','Taiwan','Turkey','Ukraine','United Kingdom','United States','Vatican City','Yugoslavia'];
 $bad=[]; $sent=[]; foreach(Kunaki_API_Client::SUPPORTED_COUNTRIES as $cc){ $nm=Kunaki_API_Client::get_country_name($cc); $sent[]=$nm; if(!in_array($nm,$kunaki,true)) $bad[$cc]=$nm; }
 t('every supported country is sent with a name on Kunaki\'s list', !$bad, $bad);
 t('supported countries cover all of Kunaki\'s list except Yugoslavia', array_values(array_diff($kunaki,$sent))===['Yugoslavia'], array_diff($kunaki,$sent));
 t('password encrypted at rest', false===strpos($GLOBALS['wpdb']->get_var("SELECT option_value FROM {$GLOBALS['wpdb']->options} WHERE option_name='kunaki_wc_password'"),'S3cret'));
 // Reading the option gives the stored value, so nothing that reads options (a REST route, an export) is handed the password.
 $raw=(string)get_option('kunaki_wc_password');
 t('a plain read of the option gives the stored, encrypted value, not the password', ''!==$raw && false===strpos($raw,'S3cret') && $raw===$GLOBALS['wpdb']->get_var("SELECT option_value FROM {$GLOBALS['wpdb']->options} WHERE option_name='kunaki_wc_password'"), $raw);
 t('the plugin reads the password decrypted', 'S3cret-Stage-Pw!'===kunaki_wc_get_password(), kunaki_wc_get_password());
 // What an options import or WordPress's all-options screen does: save back what was read.
 update_option('kunaki_wc_password',get_option('kunaki_wc_password'));
 t('saving back what a plain read returned leaves the password as it was', 'S3cret-Stage-Pw!'===kunaki_wc_get_password() && $raw===get_option('kunaki_wc_password'), [kunaki_wc_get_password(),get_option('kunaki_wc_password')]);
 // Real DB compare-and-swap.
 $st=wp_json_encode(['state'=>'open','failure_count'=>5,'last_failure_at'=>time()-999,'opened_at'=>time()-999]); update_option('kunaki_wc_circuit_breaker',$st,false);
 $a=new Kunaki_Circuit_Breaker(); $x=$a->pre_request(); $y=$a->pre_request(); t('first caller probes, second is blocked', true===$x && is_wp_error($y), [$x,$y]);
 $a->post_request(simplexml_load_string('<R/>')); t('successful probe closes circuit','closed'===$a->get_state()['state']);
 update_option('kunaki_wc_circuit_breaker',$st,false); foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $zz) wc_get_order($zz)->update_status('cancelled'); $o=mk($ids['disc']); $w=wc_get_order($o); $w->set_status('processing'); $w->save(); foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q); $w=wc_get_order($o); $w->update_meta_data('_kunaki_order_id','K1');$w->update_meta_data('_kunaki_submitted','yes'); $w->save(); update_option('mock_kunaki_mode','ok');
 (new Kunaki_Order_Status_Sync())->sync_all_pending_orders(); t('sync cron probes and closes circuit after cooldown (no checkout traffic)','closed'===$a->get_state()['state'],$a->get_state());
 $c=\Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_plugins_for_feature('cart_checkout_blocks'); echo 'blocks-compat: '.wp_json_encode($c)."\n";
 break;
case 'alerts':
 // No mail server in the container: capture mail and Slack posts instead of sending them.
 $GLOBALS['mails']=[]; $GLOBALS['slack']=[]; $GLOBALS['mail_ok']=true;
 // WooCommerce's own order emails go through wp_mail too, so only count mail to the alert address.
 // Setting mail_ok to false makes every send fail, as a broken mail server would.
 // Setting it to 'throw' makes a send to the alert address throw, as a broken mail plugin would.
 add_filter('pre_wp_mail',function($r,$a){ $mine='ops@example.com'===($a['to']??''); if($mine) $GLOBALS['mails'][]=$a; if($mine && 'throw'===$GLOBALS['mail_ok']) throw new RuntimeException('mail plugin blew up'); return false!==$GLOBALS['mail_ok']; },10,2);
 add_filter('pre_http_request',function($r,$args,$url){ if(false===strpos($url,'slack')) return $r; $GLOBALS['slack'][]=$url; return ['headers'=>[],'body'=>'ok','response'=>['code'=>200,'message'=>'OK'],'cookies'=>[]]; },5,3);
 $pending=function(){ return as_get_scheduled_actions(['hook'=>'kunaki_wc_send_alert','status'=>'pending','per_page'=>-1],'ids'); };
 $run_alerts=function() use($pending){ foreach($pending() as $a) ActionScheduler::runner()->process_action($a,'stage'); };
 $reset=function(){ $GLOBALS['mails']=[]; $GLOBALS['slack']=[]; };
 $subjects=function(){ return array_map(fn($m)=>$m['subject'],$GLOBALS['mails']); };
 // An order with a disc but no Kunaki shipping line fails permanently.
 $bad_order=function() use($ids){ $o=wc_create_order(); $o->add_product(wc_get_product($ids['disc']),1); $o->set_shipping_first_name('A');$o->set_shipping_last_name('B');$o->set_shipping_address_1('1 St');$o->set_shipping_city('NYC');$o->set_shipping_state('NY');$o->set_shipping_postcode('10001');$o->set_shipping_country('US'); $o->save(); $o->set_status('processing'); $o->save(); run_queue(); return $o->get_id(); };
 foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker'); delete_option('kunaki_wc_alert_outage_open');
 foreach($pending() as $a) ActionScheduler::store()->cancel_action($a);

 update_option('kunaki_wc_alerts_enabled','no'); update_option('kunaki_wc_alert_email_address','ops@example.com');
 $id=$bad_order(); $run_alerts();
 t('alerts off: permanent failure sends nothing', !$GLOBALS['mails'] && !$pending(), $GLOBALS['mails']);
 t('order is marked as needing attention', 'yes'===wc_get_order($id)->get_meta('_kunaki_fulfillment_exhausted'));

 update_option('kunaki_wc_alerts_enabled','yes'); update_option('kunaki_wc_alert_email_enabled','yes'); update_option('kunaki_wc_alert_email_address','ops@example.com');
 update_option('kunaki_wc_alert_slack_enabled','yes'); update_option('kunaki_wc_alert_slack_webhook','https://hooks.slack.com/services/T0/B0/X0');
 t('Slack webhook URL is saved', 'https://hooks.slack.com/services/T0/B0/X0'===get_option('kunaki_wc_alert_slack_webhook'));

 $reset(); $id=$bad_order();
 t('alert is queued, not sent during the request', !$GLOBALS['mails'] && 1===count($pending()), $GLOBALS['mails']);
 $run_alerts(); $o=wc_get_order($id);
 t('permanent failure emails the alert address once', 1===count($GLOBALS['mails']) && 'ops@example.com'===$GLOBALS['mails'][0]['to'], $GLOBALS['mails']);
 t('email names the order and links to it', false!==strpos($GLOBALS['mails'][0]['subject']??'','#'.$o->get_order_number()) && false!==strpos($GLOBALS['mails'][0]['message']??'',$o->get_edit_order_url()), $GLOBALS['mails']);
 t('email says what went wrong', false!==strpos($GLOBALS['mails'][0]['message']??'','No matching Kunaki shipping method'), $GLOBALS['mails']);
 t('Slack gets the same alert', 1===count($GLOBALS['slack']) && 0===strpos($GLOBALS['slack'][0],'https://hooks.slack.com/'), $GLOBALS['slack']);

 // An order alert whose job runs while the order is being sent (a lock row stands in for the send) is put off until the
 // lock is over, then checked again. The send left the order held without an alert of its own, so it is sent then.
 $reset(); $id=$bad_order(); global $wpdb; $wpdb->insert($wpdb->options,['option_name'=>"_kunaki_lock_{$id}",'option_value'=>(string)(time()+300),'autoload'=>'no']);
 $run_alerts(); $next=as_next_scheduled_action('kunaki_wc_send_alert');
 t('order alert is put off while the order is being sent', !$GLOBALS['mails'] && 1===count($pending()) && $next>=time()+4*MINUTE_IN_SECONDS, [$subjects(),count($pending()),$next,time()]);
 $wpdb->delete($wpdb->options,['option_name'=>"_kunaki_lock_{$id}"]); $run_alerts();
 t('put-off order alert is sent once the send is over, as the order is still held', 1===count($GLOBALS['mails']) && 1===count($GLOBALS['slack']) && !$pending(), [$subjects(),count($pending())]);
 // A Retry records a result of its own after the alert was put off (it fails permanently again, which raises its own
 // alert), so the put-off one would be a second, older copy of the same news: only one is sent. Retry, because nothing
 // else sends a held order. The order is held without the flag that has Retry choose its shipping, as one held before
 // the flag existed, so the Retry fails with the same message as the first failure. Started as a new second begins,
 // after that first failure, so the new failure is recorded in the same second the alert was put off, as when Kunaki
 // turns an order down at once. Compared with the put-off time, it wasn't newer.
 $reset(); $id=$bad_order(); $o=wc_get_order($id); $o->delete_meta_data('_kunaki_needs_shipping'); $o->save();
 $wpdb->insert($wpdb->options,['option_name'=>"_kunaki_lock_{$id}",'option_value'=>(string)(time()+300),'autoload'=>'no']);
 $s=time(); while(time()===$s) usleep(5000);
 $run_alerts(); $wpdb->delete($wpdb->options,['option_name'=>"_kunaki_lock_{$id}"]);
 (new Kunaki_Order_Fulfillment())->prepare_for_retry($id); $queued=count($pending()); $run_alerts();
 t('put-off order alert is not sent when the send recorded a result that raised its own alert', 2===$queued && 1===count($GLOBALS['mails']) && 1===count($GLOBALS['slack']) && !$pending(), [$queued,$subjects(),count($pending())]);

 // Retries exhausted: the retry cron finds an order at the limit.
 $reset(); $id=mk($ids['disc'],0,'processing'); foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $a) ActionScheduler::store()->cancel_action($a);
 $o=wc_get_order($id); $o->update_meta_data('_kunaki_fulfillment_error','Connection timed out'); $o->update_meta_data('_kunaki_fulfillment_attempts',3); $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',time()-DAY_IN_SECONDS)); $o->save();
 do_action('kunaki_wc_retry_failed_orders'); $run_alerts();
 $mine=array_values(array_filter($GLOBALS['mails'],fn($m)=>false!==strpos($m['subject'],'#'.wc_get_order($id)->get_order_number())));
 t('retries exhausted sends one alert with the last error', 1===count($mine) && false!==strpos($mine[0]['message'],'Connection timed out') && false!==strpos($mine[0]['message'],'3 attempts'), $GLOBALS['mails']);
 do_action('kunaki_wc_retry_failed_orders'); $run_alerts();
 t('next retry run does not alert again', 1===count(array_filter($GLOBALS['mails'],fn($m)=>false!==strpos($m['subject'],'#'.wc_get_order($id)->get_order_number()))), $subjects());

 // The last automatic attempt fails: the order is held there and then, with its alert, instead of showing
 // "Retrying automatically" until the next retry run. Other processing orders are cancelled so only this one is sent.
 // A long break left on record by an earlier scenario would hold the order as one that waited through it, so it is
 // set aside while this runs.
 $gap=get_option(Kunaki_Catch_Up::LAST_GAP_OPTION); delete_option(Kunaki_Catch_Up::LAST_GAP_OPTION);
 $reset(); foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 $id=mk($ids['disc'],0,'processing'); foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $a) ActionScheduler::store()->cancel_action($a);
 $o=wc_get_order($id); $o->update_meta_data('_kunaki_fulfillment_error','Connection timed out'); $o->update_meta_data('_kunaki_fulfillment_attempts',2); $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',time()-DAY_IN_SECONDS)); $o->save();
 update_option('mock_kunaki_mode','down'); do_action('kunaki_wc_retry_failed_orders'); update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker');
 $o=Kunaki_Order_Fulfillment::read_order_from_db($id); $state=Kunaki_Order_Fulfillment::get_failure_state($o); $run_alerts();
 $mine=array_values(array_filter($GLOBALS['mails'],fn($m)=>false!==strpos($m['subject'],'#'.$o->get_order_number())));
 t('last automatic attempt failing holds the order at once, with one alert', 'exhausted'===$state && 3===(int)$o->get_meta('_kunaki_fulfillment_attempts') && ''===(string)$o->get_meta('_kunaki_fulfillment_error') && 1===count($mine) && false!==strpos($mine[0]['message'],'mock outage') && false!==strpos($mine[0]['message'],'3 attempts'), [$state,$o->get_meta('_kunaki_fulfillment_attempts'),$o->get_meta('_kunaki_fulfillment_last_error'),$subjects()]);
 if(false!==$gap) update_option(Kunaki_Catch_Up::LAST_GAP_OPTION,$gap,false);

 // Declined by Kunaki, found by status sync.
 $reset(); foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 $id=mk($ids['disc'],0,'processing'); foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $a) ActionScheduler::store()->cancel_action($a);
 $o=wc_get_order($id); $o->update_meta_data('_kunaki_order_id','KDEC1'); $o->update_meta_data('_kunaki_submitted','yes'); $o->save();
 update_option('mock_kunaki_status','DECLINED'); (new Kunaki_Order_Status_Sync())->sync_all_pending_orders(); $run_alerts();
 t('declined order goes on hold', 'on-hold'===wc_get_order($id)->get_status());
 t('declined order sends one alert naming the Kunaki order', 1===count($GLOBALS['mails']) && false!==strpos($GLOBALS['mails'][0]['subject'],'declined') && false!==strpos($GLOBALS['mails'][0]['message'],'KDEC1'), $GLOBALS['mails']);
 update_option('mock_kunaki_status','PROCESSING');

 // Outage: one alert per outage, recovery only once it stays up.
 $reset(); $cb=new Kunaki_Circuit_Breaker(); $threshold=(int)get_option('kunaki_wc_circuit_threshold',5);
 for($i=0;$i<$threshold;$i++) $cb->post_request(new WP_Error('http_request_failed','mock outage'));
 $run_alerts();
 t('circuit trip sends one outage alert', 'open'===$cb->get_state()['state'] && 1===count($GLOBALS['mails']) && false!==strpos($GLOBALS['mails'][0]['subject'],'outage'), $subjects());
 update_option('kunaki_wc_circuit_breaker',wp_json_encode(['state'=>'half_open','failure_count'=>$threshold,'last_failure_at'=>time(),'opened_at'=>time()-999]),false);
 $cb->post_request(new WP_Error('http_request_failed','still down')); $run_alerts();
 t('failed recovery check does not alert again', 1===count($GLOBALS['mails']), $subjects());
 update_option('kunaki_wc_circuit_breaker',wp_json_encode(['state'=>'half_open','failure_count'=>$threshold,'last_failure_at'=>time(),'opened_at'=>time()-999]),false);
 $cb->post_request(simplexml_load_string('<R><ErrorCode>0</ErrorCode></R>'));
 $next=as_next_scheduled_action('kunaki_wc_send_alert');
 t('recovery is checked again in 15 minutes, not reported at once', 1===count($GLOBALS['mails']) && $next>=time()+14*MINUTE_IN_SECONDS, [$next,time()]);
 $run_alerts();
 t('recovery alert sent once the API is still up', 2===count($GLOBALS['mails']) && false!==strpos($GLOBALS['mails'][1]['subject'],'recovered'), $subjects());

 // An outage alert nobody received is sent again at the next failed check.
 $flag=function(){ global $wpdb; return $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='kunaki_wc_alert_outage_open'"); };
 $reset(); $GLOBALS['mail_ok']=false; update_option('kunaki_wc_alert_slack_enabled','no'); delete_option('kunaki_wc_circuit_breaker');
 for($i=0;$i<$threshold;$i++) $cb->post_request(new WP_Error('http_request_failed','mock outage'));
 t('outage is flagged while its alert is queued', null!==$flag() && 1===count($pending()), [$flag(),count($pending())]);
 $run_alerts();
 t('outage alert that could not be delivered does not count as sent', 1===count($GLOBALS['mails']) && null===$flag(), [$subjects(),$flag()]);
 $GLOBALS['mail_ok']=true; update_option('kunaki_wc_circuit_breaker',wp_json_encode(['state'=>'half_open','failure_count'=>$threshold,'last_failure_at'=>time(),'opened_at'=>time()-999]),false);
 $cb->post_request(new WP_Error('http_request_failed','still down')); $run_alerts();
 t('next failed check sends the outage alert', 2===count($GLOBALS['mails']) && false!==strpos($GLOBALS['mails'][1]['subject'],'outage') && null!==$flag(), $subjects());
 delete_option('kunaki_wc_circuit_breaker'); delete_option('kunaki_wc_alert_outage_open'); update_option('kunaki_wc_alert_slack_enabled','yes');

 // Alerts turned off before the API recovers: the outage is forgotten, so the next one alerts.
 $reset(); for($i=0;$i<$threshold;$i++) $cb->post_request(new WP_Error('http_request_failed','mock outage'));
 $run_alerts(); update_option('kunaki_wc_alerts_enabled','no');
 update_option('kunaki_wc_circuit_breaker',wp_json_encode(['state'=>'half_open','failure_count'=>$threshold,'last_failure_at'=>time(),'opened_at'=>time()-999]),false);
 $cb->post_request(simplexml_load_string('<R><ErrorCode>0</ErrorCode></R>'));
 t('recovery while alerts are off forgets the outage', 1===count($GLOBALS['mails']) && null===$flag() && !$pending(), [$subjects(),$flag(),count($pending())]);
 update_option('kunaki_wc_alerts_enabled','yes');
 for($i=0;$i<$threshold;$i++) $cb->post_request(new WP_Error('http_request_failed','mock outage'));
 $run_alerts();
 t('next outage after alerts are turned back on is alerted', 2===count($GLOBALS['mails']) && false!==strpos($GLOBALS['mails'][1]['subject'],'outage') && null!==$flag(), $subjects());
 delete_option('kunaki_wc_circuit_breaker'); delete_option('kunaki_wc_alert_outage_open');

 // An order alert nobody received is sent again an hour later, and given up on after three resends.
 $reset(); $GLOBALS['mail_ok']=false; update_option('kunaki_wc_alert_slack_enabled','no');
 $bad_order(); $run_alerts(); $next=as_next_scheduled_action('kunaki_wc_send_alert');
 t('order alert that could not be delivered is queued again for an hour later', 1===count($GLOBALS['mails']) && 1===count($pending()) && $next>=time()+59*MINUTE_IN_SECONDS, [$subjects(),count($pending()),$next,time()]);
 $GLOBALS['mail_ok']=true; $run_alerts();
 t('the resend delivers the order alert', 2===count($GLOBALS['mails']) && !$pending(), [$subjects(),count($pending())]);
 $reset(); $GLOBALS['mail_ok']=false; $bad_order(); for($i=0;$i<8;$i++) $run_alerts();
 t('order alert is given up on after three resends', 4===count($GLOBALS['mails']) && !$pending(), [count($GLOBALS['mails']),count($pending())]);
 // An order cancelled before its alert is resent has nothing left to retry, so the resend is dropped.
 $reset(); $id=$bad_order(); $run_alerts(); $GLOBALS['mail_ok']=true; wc_get_order($id)->update_status('cancelled');
 t('cancelled order still carries its failure', 'yes'===wc_get_order($id)->get_meta('_kunaki_fulfillment_exhausted') && 1===count($pending()), [wc_get_order($id)->get_meta('_kunaki_fulfillment_exhausted'),count($pending())]);
 $run_alerts();
 t('order cancelled before the resend is not alerted', 1===count($GLOBALS['mails']) && !$pending(), [$subjects(),count($pending())]);
 // A send that throws counts as not delivered too: the alert is queued again, and the other channel is still tried.
 $reset(); $GLOBALS['mail_ok']='throw'; $bad_order(); $run_alerts();
 t('order alert whose email throws is queued again', 1===count($GLOBALS['mails']) && 1===count($pending()), [$subjects(),count($pending())]);
 foreach($pending() as $a) ActionScheduler::store()->cancel_action($a);
 update_option('kunaki_wc_alert_slack_enabled','yes');
 $reset(); $bad_order(); $run_alerts();
 t('email that throws does not stop Slack', 1===count($GLOBALS['mails']) && 1===count($GLOBALS['slack']) && !$pending(), [$subjects(),$GLOBALS['slack'],count($pending())]);
 $GLOBALS['mail_ok']=true;

 // Queueing that throws. Older Action Scheduler (3.4.0, for one) lets an error from its store through instead of returning 0.
 // The version here catches it, so a filter that runs outside that catch throws in its place. It only throws for alert jobs.
 $GLOBALS['queue_throws']='';
 foreach(['now'=>'pre_as_enqueue_async_action','later'=>'pre_as_schedule_single_action'] as $which=>$filter) add_filter($filter,function($pre,...$a) use($which){ if($which===$GLOBALS['queue_throws'] && in_array('kunaki_wc_send_alert',$a,true)) throw new RuntimeException('Error saving action'); return $pre; },10,7);
 $failed=function(){ return count(as_get_scheduled_actions(['hook'=>'kunaki_wc_send_alert','status'=>'failed','per_page'=>-1],'ids')); };
 // An order alert that can't be queued is sent during the request instead of being lost.
 $reset(); $GLOBALS['queue_throws']='now'; $bad_order(); $GLOBALS['queue_throws']='';
 t('order alert is sent at once when queueing it throws', 1===count($GLOBALS['mails']) && 1===count($GLOBALS['slack']) && !$pending(), [$subjects(),$GLOBALS['slack'],count($pending())]);
 // An alert nobody received, whose resend then can't be queued: the send job finishes instead of failing.
 $reset(); $GLOBALS['mail_ok']=false; update_option('kunaki_wc_alert_slack_enabled','no'); $before=$failed();
 $bad_order(); $GLOBALS['queue_throws']='later'; $run_alerts(); $GLOBALS['queue_throws']='';
 t('send job finishes when queueing the resend throws', 1===count($GLOBALS['mails']) && !$pending() && $before===$failed(), [$subjects(),count($pending()),$before,$failed()]);
 $GLOBALS['mail_ok']=true; update_option('kunaki_wc_alert_slack_enabled','yes');
 // A recovery whose 15-minute check can't be queued is reported at once, and the outage is forgotten.
 $reset(); delete_option('kunaki_wc_circuit_breaker'); for($i=0;$i<$threshold;$i++) $cb->post_request(new WP_Error('http_request_failed','mock outage'));
 $run_alerts(); update_option('kunaki_wc_circuit_breaker',wp_json_encode(['state'=>'half_open','failure_count'=>$threshold,'last_failure_at'=>time(),'opened_at'=>time()-999]),false);
 $GLOBALS['queue_throws']='later'; $cb->post_request(simplexml_load_string('<R><ErrorCode>0</ErrorCode></R>')); $GLOBALS['queue_throws']='';
 t('recovery is reported at once when queueing its check throws', 2===count($GLOBALS['mails']) && false!==strpos($GLOBALS['mails'][1]['subject']??'','recovered') && null===$flag() && !$pending(), [$subjects(),$flag(),count($pending())]);
 foreach($pending() as $a) ActionScheduler::store()->cancel_action($a);
 delete_option('kunaki_wc_circuit_breaker'); delete_option('kunaki_wc_alert_outage_open');

 // The message throws while it is built: a filter on admin_url(), which the outage alert links through. Nobody was told, so the outage must not count as reported.
 $GLOBALS['url_throws']=false; add_filter('admin_url',function($u){ if($GLOBALS['url_throws']) throw new RuntimeException('admin_url filter blew up'); return $u; });
 // Built during the request, because the alert couldn't be queued.
 $reset(); $GLOBALS['url_throws']=true; $GLOBALS['queue_throws']='now';
 for($i=0;$i<$threshold;$i++) $cb->post_request(new WP_Error('http_request_failed','mock outage'));
 $GLOBALS['queue_throws']=''; $GLOBALS['url_throws']=false;
 t('outage alert that throws while built during the request does not count as sent', !$GLOBALS['mails'] && null===$flag() && !$pending(), [$subjects(),$flag(),count($pending())]);
 // Built by its queued job. The job finishes instead of failing.
 delete_option('kunaki_wc_circuit_breaker'); delete_option('kunaki_wc_alert_outage_open'); $before=$failed();
 for($i=0;$i<$threshold;$i++) $cb->post_request(new WP_Error('http_request_failed','mock outage'));
 $GLOBALS['url_throws']=true; $run_alerts(); $GLOBALS['url_throws']=false;
 t('outage alert that throws while built by its job does not count as sent', !$GLOBALS['mails'] && null===$flag() && $before===$failed(), [$subjects(),$flag(),$before,$failed()]);
 update_option('kunaki_wc_circuit_breaker',wp_json_encode(['state'=>'half_open','failure_count'=>$threshold,'last_failure_at'=>time(),'opened_at'=>time()-999]),false);
 $cb->post_request(new WP_Error('http_request_failed','still down')); $run_alerts();
 t('next failed check sends that outage alert', 1===count($GLOBALS['mails']) && false!==strpos($GLOBALS['mails'][0]['subject'],'outage') && null!==$flag(), [$subjects(),$flag()]);
 delete_option('kunaki_wc_circuit_breaker'); delete_option('kunaki_wc_alert_outage_open');

 // The saved password can't be decrypted, as after a change of salts: one alert, and orders wait for it to be entered again.
 $reset(); global $wpdb; $wpdb->update($wpdb->options,['option_value'=>base64_encode(random_bytes(48))],['option_name'=>'kunaki_wc_password']); wp_cache_flush();
 new Kunaki_API_Client(); // Any use of the API reads the password, a shopper's shipping rates included.
 t('unreadable password is flagged and its alert queued, not sent during the request', 'yes'===get_option('kunaki_wc_decrypt_failed') && !$GLOBALS['mails'] && 1===count($pending()), [get_option('kunaki_wc_decrypt_failed'),$subjects(),count($pending())]);
 $run_alerts();
 t('unreadable password sends one alert that links to the settings', 1===count($GLOBALS['mails']) && false!==strpos($GLOBALS['mails'][0]['subject'],'password') && false!==strpos($GLOBALS['mails'][0]['message'],'tab=kunaki') && 1===count($GLOBALS['slack']), [$GLOBALS['mails'],$GLOBALS['slack']]);
 $id=mk($ids['disc'],0,'processing'); run_queue(); new Kunaki_API_Client(); $run_alerts(); $o=wc_get_order($id);
 t('orders wait without using up retries, and nothing alerts again', 1===count($GLOBALS['mails']) && !$pending() && ''!==(string)$o->get_meta('_kunaki_fulfillment_error') && ''===(string)$o->get_meta('_kunaki_fulfillment_attempts') && 'yes'!==$o->get_meta('_kunaki_fulfillment_exhausted'), [$subjects(),count($pending()),$o->get_meta('_kunaki_fulfillment_error'),$o->get_meta('_kunaki_fulfillment_attempts')]);
 update_option('kunaki_wc_password','S3cret-Stage-Pw!'); do_action('kunaki_wc_retry_failed_orders');
 t('the waiting order is sent once the password is saved again', 'yes'===wc_get_order($id)->get_meta('_kunaki_submitted') && 'yes'!==get_option('kunaki_wc_decrypt_failed'), [wc_get_order($id)->get_meta('_kunaki_fulfillment_error'),get_option('kunaki_wc_decrypt_failed')]);

 update_option('kunaki_wc_alert_slack_webhook','https://evil.example/hook');
 t('non-Slack webhook URL is not saved', ''===get_option('kunaki_wc_alert_slack_webhook'), get_option('kunaki_wc_alert_slack_webhook'));
 delete_option('kunaki_wc_alert_slack_webhook'); add_option('kunaki_wc_alert_slack_webhook','http://hooks.slack.com/services/T0/B0/X0');
 t('add_option is checked too, and plain http is refused', ''===get_option('kunaki_wc_alert_slack_webhook'), get_option('kunaki_wc_alert_slack_webhook'));

 // Leave an outage flagged and its recovery check queued, with alerts off, so deactivation can be checked to clear both.
 $reset(); for($i=0;$i<$threshold;$i++) $cb->post_request(new WP_Error('http_request_failed','mock outage'));
 $run_alerts(); update_option('kunaki_wc_circuit_breaker',wp_json_encode(['state'=>'half_open','failure_count'=>$threshold,'last_failure_at'=>time(),'opened_at'=>time()-999]),false);
 $cb->post_request(simplexml_load_string('<R><ErrorCode>0</ErrorCode></R>'));
 update_option('kunaki_wc_alerts_enabled','no'); update_option('kunaki_wc_alert_slack_enabled','no');
 t('a flagged outage and a queued alert are left for the deactivation check', 1===count($GLOBALS['mails']) && null!==$flag() && 1===count($pending()), [$subjects(),$flag(),count($pending())]);
 break;
case 'listener':
 // Another plugin's listener throws on the plugin's public actions. That must not undo what the plugin just did.
 foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 $cancel_queued=function(){ foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $a) ActionScheduler::store()->cancel_action($a); };
 $cancel_queued(); update_option('mock_kunaki_mode','ok'); delete_option('mock_kunaki_log');
 add_action('kunaki_wc_circuit_breaker_closed',function(){ throw new RuntimeException('listener blew up'); },1);
 add_action('kunaki_wc_order_needs_attention',function(){ throw new RuntimeException('listener blew up'); },1);
 // The submission is the request that closes the circuit, so the listener throws just after Kunaki accepts the order.
 update_option('kunaki_wc_circuit_breaker',wp_json_encode(['state'=>'open','failure_count'=>5,'last_failure_at'=>time()-999,'opened_at'=>time()-999]),false);
 $id=mk($ids['disc'],0,'processing'); run_queue(); $o=wc_get_order($id);
 t('order accepted while a breaker listener throws is recorded as submitted', 'yes'===$o->get_meta('_kunaki_submitted') && 0===strpos((string)$o->get_meta('_kunaki_order_id'),'KUN') && ''===(string)$o->get_meta('_kunaki_fulfillment_error'), $o->get_meta_data());
 t('circuit closed by that submission', 'closed'===(new Kunaki_Circuit_Breaker())->get_state()['state'] && log_has('<Order>'));
 // Retry run with two orders out of retries: the listener throws on the first.
 $spent=function() use($ids,$cancel_queued){ $id=mk($ids['disc'],0,'processing'); $cancel_queued(); $o=wc_get_order($id); $o->update_meta_data('_kunaki_fulfillment_error','Connection timed out'); $o->update_meta_data('_kunaki_fulfillment_attempts',(int)get_option('kunaki_wc_max_retries',3)); $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',time()-DAY_IN_SECONDS)); $o->save(); return $id; };
 $a=$spent(); $b=$spent(); $threw='';
 try { do_action('kunaki_wc_retry_failed_orders'); } catch(Throwable $e){ $threw=$e->getMessage(); }
 t('retry run finishes when an order listener throws', ''===$threw && 'yes'===wc_get_order($a)->get_meta('_kunaki_fulfillment_exhausted') && 'yes'===wc_get_order($b)->get_meta('_kunaki_fulfillment_exhausted'), [$threw,wc_get_order($a)->get_meta('_kunaki_fulfillment_exhausted'),wc_get_order($b)->get_meta('_kunaki_fulfillment_exhausted')]);
 break;
case 'catchup1':
 // The plugin is deactivated while this runs, so no plugin class may be used here.
 t('catch-up: the plugin is inactive while these orders are paid', !class_exists('Kunaki_Order_Fulfillment'));
 foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker'); delete_option('mock_kunaki_two_rates'); delete_option('kunaki_wc_catch_up_notice'); delete_option('kunaki_wc_catch_up_unreported');
 // Backdate the start of the gap so the older orders below fall inside it.
 update_option('kunaki_wc_catch_up',['from'=>time()-60*DAY_IN_SECONDS],false);
 $paid=function($id,$ago){ $o=wc_get_order($id); $o->set_date_paid(time()-$ago); $o->save(); return $id; };
 $c=[];
 $c['a']=mk($ids['disc'],0,'processing');                               // paid now, Kunaki shipping from checkout
 $c['b']=$paid(mk($ids['disc'],0,'processing'),3*DAY_IN_SECONDS);       // paid 3 days ago
 $c['c']=$paid(mk($ids['disc'],0,'processing'),40*DAY_IN_SECONDS);      // older than the scan looks
 $c['d']=mk($ids['album'],$ids['var']['Sticker'],'processing');         // no discs
 $c['e']=mk($ids['disc'],0,'processing',false);                         // paid now, placed while inactive: no Kunaki shipping
 $c['f']=mk($ids['disc'],0,'processing',false);
 // Paid now with Kunaki shipping, so the scan would send these. catchup2 gives each a reason to be left alone.
 $c['h']=mk($ids['disc'],0,'processing'); $c['i']=mk($ids['disc'],0,'processing'); $c['j']=mk($ids['disc'],0,'processing');
 // What 1.4.0 left on an order with no Kunaki shipping line: failed for good, never told what Retry would do.
 $c['g']=mk($ids['disc'],0,'processing',false); $o=wc_get_order($c['g']); $o->update_meta_data('_kunaki_fulfillment_exhausted','yes'); $o->update_meta_data('_kunaki_fulfillment_last_error','No matching Kunaki shipping method found on this order.'); $o->save();
 // Part-way through its retries when the plugin went inactive, three days ago by its last failure.
 $c['m']=mk($ids['disc'],0,'processing'); $o=wc_get_order($c['m']); $o->update_meta_data('_kunaki_fulfillment_error','Connection timed out'); $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',time()-3*DAY_IN_SECONDS)); $o->update_meta_data('_kunaki_fulfillment_attempts',1); $o->save();
 // A disc and a sticker, paid now. The disc is refunded before the plugin comes back, so there is nothing left to send. The sticker keeps the order in Processing.
 list($c['r'],$it)=mkq([$ids['disc']=>1,$ids['var']['Sticker']=>1],'processing'); $rf=refund_line($c['r'],$it[$ids['disc']],1); $ro=wc_get_order($c['r']);
 t('catch-up: a disc is refunded while the plugin is inactive, and its order stays in Processing', !is_wp_error($rf) && 'processing'===$ro->get_status() && -1===$ro->get_qty_refunded_for_item($it[$ids['disc']]), is_wp_error($rf)?$rf->get_error_message():[$ro->get_status(),$ro->get_qty_refunded_for_item($it[$ids['disc']])]);
 update_option('stage_catchup',$c,false); delete_option('mock_kunaki_log');
 $a=wc_get_order($c['a']);
 t('catch-up: an order paid while inactive gets a paid date', (bool)$a->get_date_paid());
 t('catch-up: an order paid while inactive has no Kunaki record and nothing queued', ''===(string)$a->get_meta('_kunaki_submitted') && ''===(string)$a->get_meta('_kunaki_fulfillment_error') && !as_next_scheduled_action('kunaki_wc_submit_order',['order_id'=>$c['a']],'kunaki-woocommerce'), $a->get_meta_data());
 break;
case 'catchup2':
 $c=get_option('stage_catchup'); $f=new Kunaki_Order_Fulfillment();
 $m=function($id,$k){ return (string)wc_get_order($id)->get_meta($k); };
 $kmeta=function($id){ return array_values(array_filter(array_map(fn($d)=>$d->key,wc_get_order($id)->get_meta_data()),fn($k)=>0===strpos($k,'_kunaki'))); };
 $pending=function(){ return as_get_scheduled_actions(['hook'=>'kunaki_wc_send_alert','status'=>'pending','per_page'=>-1],'ids'); };
 $log=function(){ return get_option('mock_kunaki_log',[]); };
 $listed=function(){ return array_map(fn($o)=>$o->get_id(),(new Kunaki_Retry_Queue())->get_failed_orders()); };
 // The alerts case leaves alerts off. Turn email alerts on so the alert for a held order is exercised.
 update_option('kunaki_wc_alert_email_address','ops@example.com'); update_option('kunaki_wc_alert_email_enabled','yes'); update_option('kunaki_wc_alerts_enabled','yes');
 // Three orders the scan must leave alone, for reasons unit tests can only fake: a submission queued in
 // Action Scheduler, a held submission lock, and a durable "submitted" marker.
 global $wpdb; $row=function($name,$value) use($wpdb){ $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",$name,$value)); };
 as_enqueue_async_action('kunaki_wc_submit_order',['order_id'=>$c['h']],'kunaki-woocommerce'); $row('_kunaki_lock_'.$c['i'],(string)(time()+300)); $row('_kunaki_submitted_'.$c['j'],'KUNHAND');
 $untouched=function() use($c,$kmeta){ return !$kmeta($c['h']) && !$kmeta($c['i']) && !$kmeta($c['j']); };
 // As if the cron ran in the very second the plugin came back, after 60 days off. The order the scan hands over for sending
 // is then recorded in that second, and must not be taken for one that was already waiting when the plugin went inactive.
 update_option('kunaki_wc_catch_up_last_gap',['off'=>time()-60*DAY_IN_SECONDS,'on'=>time()],false);
 do_action('kunaki_wc_retry_failed_orders');
 t('catch-up: recent order with Kunaki shipping is sent automatically', 'yes'===$m($c['a'],'_kunaki_submitted') && log_has('<Order>'), $kmeta($c['a']));
 $an=implode("\n",array_map(fn($n)=>$n->content,wc_get_order_notes(['order_id'=>$c['a']])));
 t('catch-up: that order went through the scan, then the retry cron', false!==strpos($an,'It will be sent to Kunaki automatically') && false!==strpos($an,'Order submitted to Kunaki successfully'), $an);
 t('catch-up: orders with a queued submission, a lock or a durable marker are left alone', $untouched(), [$kmeta($c['h']),$kmeta($c['i']),$kmeta($c['j'])]);
 t('catch-up: order paid 3 days ago is held, not sent', ''===$m($c['b'],'_kunaki_submitted') && 'yes'===$m($c['b'],'_kunaki_fulfillment_exhausted') && false!==strpos($m($c['b'],'_kunaki_fulfillment_last_error'),'more than a day'), $kmeta($c['b']));
 foreach(['e','f'] as $k) t("catch-up: recent order ($k) with no Kunaki shipping is held, not sent", ''===$m($c[$k],'_kunaki_submitted') && 'yes'===$m($c[$k],'_kunaki_fulfillment_exhausted') && 'yes'===$m($c[$k],'_kunaki_needs_shipping') && false!==strpos($m($c[$k],'_kunaki_fulfillment_last_error'),'cheapest'), $kmeta($c[$k]));
 t('catch-up: only the one order was sent, and Kunaki was never asked for rates', 1===count($log()) && !log_has('<ShippingOptions'), $log());
 t('catch-up: order paid 40 days ago is outside the window', !$kmeta($c['c']), $kmeta($c['c']));
 t('catch-up: order with no discs is ignored', !$kmeta($c['d']), $kmeta($c['d']));
 t('catch-up: order that already had a record is left alone', 'No matching Kunaki shipping method found on this order.'===$m($c['g'],'_kunaki_fulfillment_last_error') && ''===$m($c['g'],'_kunaki_needs_shipping'), $kmeta($c['g']));
 t('catch-up: an order that was already waiting for a retry is held after a long break, not sent', ''===$m($c['m'],'_kunaki_submitted') && 'yes'===$m($c['m'],'_kunaki_fulfillment_exhausted') && ''===$m($c['m'],'_kunaki_fulfillment_error') && false!==strpos($m($c['m'],'_kunaki_fulfillment_last_error'),'inactive for a day or more'), $kmeta($c['m']));
 t('catch-up: an order whose disc was refunded while the plugin was off is left alone', !$kmeta($c['r']), $kmeta($c['r']));
 t('catch-up: held orders are on the Failures page', !array_diff([$c['b'],$c['e'],$c['f'],$c['m']],$listed()) && !in_array($c['r'],$listed(),true), $listed());
 t('catch-up: the notice counts the 4 held orders', 4===(int)get_option('kunaki_wc_catch_up_notice'), get_option('kunaki_wc_catch_up_notice'));
 // A checkout that was under way at reactivation can still be paid, so the scan looks once more after five minutes.
 $st=get_option('kunaki_wc_catch_up');
 t('catch-up: the scan stays pending for a second look', is_array($st) && 0===($st['cursor']??null) && isset($st['floor']) && !isset($st['reach']), $st);
 // Ten minutes on, as the scan sees it: its window is ten minutes further in the past.
 if(is_array($st)){ foreach(['from','to','floor'] as $k2) $st[$k2]-=600; update_option('kunaki_wc_catch_up',$st,false); } do_action('kunaki_wc_retry_failed_orders');
 t('catch-up: the second look finishes the scan and changes nothing', false===get_option('kunaki_wc_catch_up') && 4===(int)get_option('kunaki_wc_catch_up_notice') && 1===count($log()), [get_option('kunaki_wc_catch_up'),get_option('kunaki_wc_catch_up_notice'),count($log())]);
 // One alert for the four held orders, not one each. No mail server here, so the mail is captured, and so is a Slack post if the alerts case left Slack on.
 $GLOBALS['mails']=[]; add_filter('pre_wp_mail',function($r,$a){ if('ops@example.com'===($a['to']??'')) $GLOBALS['mails'][]=$a; return true; },10,2);
 add_filter('pre_http_request',function($r,$args,$url){ return false===strpos($url,'slack') ? $r : ['headers'=>[],'body'=>'ok','response'=>['code'=>200,'message'=>'OK'],'cookies'=>[]]; },5,3);
 $q=$pending(); $qa=$q ? ActionScheduler::store()->fetch_action(reset($q))->get_args() : [];
 t('catch-up: the held orders raise one alert between them, not one each', 1===count($q) && 'catch_up_orders_held'===($qa[0]??''), [count($q),$qa]);
 foreach($q as $x) ActionScheduler::runner()->process_action($x,'stage');
 $mail=$GLOBALS['mails'][0]??['subject'=>'','message'=>''];
 t('catch-up: that alert says how many orders are waiting and links to the Failures page', 1===count($GLOBALS['mails']) && false!==strpos($mail['subject'],'4 orders are waiting to be sent to Kunaki') && false!==strpos($mail['message'],'4 disc orders were not sent to Kunaki automatically') && false!==strpos($mail['message'],'page=kunaki-failed-orders') && !$pending(), $GLOBALS['mails']);
 $snap=function() use($c,$m){ $s=[]; foreach(['b','e','f','m'] as $k) foreach(['_kunaki_submitted','_kunaki_fulfillment_exhausted','_kunaki_fulfillment_last_error','_kunaki_fulfillment_failed_at','_kunaki_fulfillment_error','_kunaki_chosen_shipping'] as $key) $s[]=$m($c[$k],$key); return $s; };
 // Replay the whole window, as a scan that was interrupted and started again would.
 $s1=$snap(); $n1=count($log()); update_option('kunaki_wc_catch_up',['from'=>time()-60*DAY_IN_SECONDS,'to'=>time(),'cursor'=>0,'sent'=>0,'held'=>0],false); do_action('kunaki_wc_retry_failed_orders');
 t('catch-up: scanning the same window again changes nothing', $s1===$snap() && $n1===count($log()) && 4===(int)get_option('kunaki_wc_catch_up_notice') && is_array(get_option('kunaki_wc_catch_up')) && $untouched() && !$kmeta($c['c']) && !$kmeta($c['d']) && !$kmeta($c['r']), [$n1,count($log()),get_option('kunaki_wc_catch_up_notice'),get_option('kunaki_wc_catch_up')]);
 // Alerts are still on here, so this would catch a second alert for orders that were already reported.
 t('catch-up: the second scan raises no alert', !$pending() && 1===count($GLOBALS['mails']), [count($pending()),count($GLOBALS['mails'])]);
 update_option('kunaki_wc_alerts_enabled','no');
 // Done with the three orders that were only there to be skipped.
 foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q);
 $wpdb->delete($wpdb->options,['option_name'=>'_kunaki_lock_'.$c['i']]); $wpdb->delete($wpdb->options,['option_name'=>'_kunaki_submitted_'.$c['j']]);
 foreach(['h','i','j'] as $k) wc_get_order($c[$k])->update_status('cancelled');
 // The five minutes before the deactivation, on a window that closed ten minutes ago, so one run finishes it.
 // An order paid in them can have had its submission queued too late to be handed over: no record, and a paid date before the gap.
 $T=time()-2*DAY_IN_SECONDS; $back=function($id,$at){ $o=wc_get_order($id); $o->set_date_paid($at); $o->save(); return $id; };
 $c['k']=$back(mk($ids['disc'],0,'processing'),$T-120); $c['l']=$back(mk($ids['disc'],0,'processing'),$T-600);
 foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q);
 update_option('kunaki_wc_catch_up',['from'=>$T,'to'=>time()-600,'cursor'=>0,'sent'=>0,'held'=>0],false); do_action('kunaki_wc_retry_failed_orders');
 t('catch-up: an order paid two minutes before the plugin went inactive, with no record, is picked up', 'yes'===$m($c['k'],'_kunaki_fulfillment_exhausted') && false!==strpos($m($c['k'],'_kunaki_fulfillment_last_error'),'more than a day'), $kmeta($c['k']));
 t('catch-up: an order paid ten minutes before it is outside the window', !$kmeta($c['l']), $kmeta($c['l']));
 t('catch-up: a window that closed more than five minutes ago is finished in one run', false===get_option('kunaki_wc_catch_up') && 5===(int)get_option('kunaki_wc_catch_up_notice'), [get_option('kunaki_wc_catch_up'),get_option('kunaki_wc_catch_up_notice')]);
 wc_get_order($c['l'])->update_status('cancelled');
 // Retry on the held order that has shipping from checkout.
 delete_option('mock_kunaki_log'); $r=$f->prepare_for_retry($c['b']);
 t('catch-up: Retry sends the order held for its age', true===$r && 'yes'===$m($c['b'],'_kunaki_submitted'), $r);
 t('catch-up: Retry on an order with Kunaki shipping makes no rate lookup', 1===count($log()) && log_has('<Order>') && !log_has('<ShippingOptions'), $log());
 // Retry while Kunaki can't be reached.
 update_option('mock_kunaki_mode','down'); $was=[$m($c['f'],'_kunaki_fulfillment_exhausted'),$m($c['f'],'_kunaki_fulfillment_last_error'),$m($c['f'],'_kunaki_fulfillment_failed_at')]; $r=$f->prepare_for_retry($c['f']);
 t('catch-up: Retry with Kunaki unreachable sends nothing and says why', is_wp_error($r) && ''!==$r->get_error_message() && ''===$m($c['f'],'_kunaki_submitted'), $r);
 t('catch-up: that order keeps its record and stays on the Failures page', 'yes'===$was[0] && $was===[$m($c['f'],'_kunaki_fulfillment_exhausted'),$m($c['f'],'_kunaki_fulfillment_last_error'),$m($c['f'],'_kunaki_fulfillment_failed_at')] && ''===$m($c['f'],'_kunaki_chosen_shipping') && in_array($c['f'],$listed(),true), [$kmeta($c['f']),$listed()]);
 update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker');
 // Retry on an order with no Kunaki shipping: the dearer rate is listed first.
 update_option('mock_kunaki_two_rates',1); delete_option('mock_kunaki_log'); $r=$f->prepare_for_retry($c['e']); $l=$log();
 t('catch-up: Retry sends the order that had no Kunaki shipping', true===$r && 'yes'===$m($c['e'],'_kunaki_submitted'), $r);
 t('catch-up: it asks Kunaki for rates, then orders', 2===count($l) && 0===strpos($l[0],'<ShippingOptions') && 0===strpos($l[1],'<Order>'), $l);
 t('catch-up: the cheaper rate is used although it is listed second', isset($l[1]) && false!==strpos($l[1],'<ShippingDescription>USPS First Class Mail</ShippingDescription>') && false===strpos($l[1],'UPS Ground'), $l);
 t('catch-up: the choice is stored on the order', 'USPS First Class Mail'===$m($c['e'],'_kunaki_chosen_shipping'), $kmeta($c['e']));
 $notes=implode("\n",array_map(fn($n)=>$n->content,wc_get_order_notes(['order_id'=>$c['e']])));
 t('catch-up: the order note names the option, its delivery time and its price', false!==strpos($notes,'Sending it with the cheapest Kunaki option for its address: USPS First Class Mail (2-5 business days), Kunaki price 6.29.'), $notes);
 // Retry on the failure from before this version: its message never said Retry would choose shipping.
 delete_option('mock_kunaki_log'); $r=$f->prepare_for_retry($c['g']);
 t('catch-up: first Retry on an older failure sends nothing and explains', is_wp_error($r) && false!==strpos($r->get_error_message(),'cheapest') && !$log() && ''===$m($c['g'],'_kunaki_submitted') && 'yes'===$m($c['g'],'_kunaki_needs_shipping'), [$r,$log()]);
 $r=$f->prepare_for_retry($c['g']); t('catch-up: second Retry sends it', true===$r && 'yes'===$m($c['g'],'_kunaki_submitted'), $r);
 // This Retry gets markup in Kunaki's name and delivery time for the option. Its note is read as the order screen prints it,
 // through WooCommerce's own view of an order's notes, which leaves links and images in.
 $rate=['name'=>'USPS First Class Mail<img src=x onerror=alert(1)>','time'=>'2-5 business days <a href="https://evil.example/pay">confirm your card</a>']; update_option('mock_kunaki_rate',$rate);
 $r=$f->prepare_for_retry($c['f']); t('catch-up: the order whose lookup failed is sent by a later Retry', true===$r && 'yes'===$m($c['f'],'_kunaki_submitted'), $r);
 delete_option('mock_kunaki_rate'); delete_option('mock_kunaki_two_rates');
 $screen=(function($id){ $notes=wc_get_order_notes(['order_id'=>$id]); ob_start(); include WC()->plugin_path().'/includes/admin/meta-boxes/views/html-order-notes.php'; return ob_get_clean(); })($c['f']);
 $shown=preg_match('#<p>\s*No Kunaki shipping option.*?</p>#s',$screen,$mm)?trim(preg_replace('/\s+/',' ',$mm[0])):'(the note is not on the order screen)';
 echo "NOTE [order screen] $shown\n";
 t('catch-up: the order screen shows Kunaki\'s name for the option and its delivery time as text, with no image or link from them', false!==strpos($shown,'USPS First Class Mail') && false!==strpos($shown,'confirm your card') && false===strpos($shown,'<img') && false===strpos($shown,'<a '), $shown);
 t('catch-up: the name is kept on the order exactly as Kunaki sent it, to be sent back with the order', $rate['name']===$m($c['f'],'_kunaki_chosen_shipping'), $m($c['f'],'_kunaki_chosen_shipping'));
 // The order that was held after waiting through the break is sent by a click, like any other held order.
 delete_option('mock_kunaki_log'); $r=$f->prepare_for_retry($c['m']);
 t('catch-up: Retry sends the order that was held after waiting', true===$r && 'yes'===$m($c['m'],'_kunaki_submitted') && 1===count($log()) && !log_has('<ShippingOptions'), [$r,$log()]);
 t('catch-up: no alert jobs are left queued', !$pending(), count($pending()));
 break;
case 'refund':
 // Refunds made between payment and submission. Kunaki manufactures and bills whatever it is sent.
 $f=new Kunaki_Order_Fulfillment(); update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker'); delete_option('mock_kunaki_two_rates');
 $m=function($id,$k){ return (string)wc_get_order($id)->get_meta($k); };
 $log=function(){ return get_option('mock_kunaki_log',[]); };
 $listed=function(){ return array_map(fn($o)=>$o->get_id(),(new Kunaki_Retry_Queue())->get_failed_orders()); };
 $notes=function($id){ return implode("\n",array_map(fn($n)=>$n->content,wc_get_order_notes(['order_id'=>$id]))); };
 $cancel_queued=function(){ foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q); };
 $disc=$ids['disc']; $sticker=$ids['var']['Sticker'];
 // Three copies, one refunded before the order is sent.
 list($id,$it)=mkq([$disc=>3]); $rf=refund_line($id,$it[$disc],1);
 t('refund: one of three copies is refunded before the order is sent', !is_wp_error($rf) && -1===wc_get_order($id)->get_qty_refunded_for_item($it[$disc]), is_wp_error($rf)?$rf->get_error_message():wc_get_order($id)->get_qty_refunded_for_item($it[$disc]));
 delete_option('mock_kunaki_log'); $o=wc_get_order($id); $o->set_status('processing'); $o->save(); run_queue();
 t('refund: Kunaki is sent the two copies that are left', 'yes'===$m($id,'_kunaki_submitted') && 1===count($log()) && false!==strpos($log()[0],'<ProductId>PXSIMPLE01</ProductId><Quantity>2</Quantity>'), $log());
 // A disc and a sticker, held for a click. Then the disc is refunded. The sticker keeps the order in Processing.
 list($id,$it)=mkq([$disc=>1,$sticker=>1],'processing'); $cancel_queued();
 $o=wc_get_order($id); $o->update_meta_data('_kunaki_fulfillment_exhausted','yes'); $o->update_meta_data('_kunaki_fulfillment_last_error','Held for a click.'); $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c')); $o->save();
 $rf=refund_line($id,$it[$disc],1);
 t('refund: a held order whose disc is refunded is still in Processing and still listed', !is_wp_error($rf) && 'processing'===wc_get_order($id)->get_status() && in_array($id,$listed(),true), is_wp_error($rf)?$rf->get_error_message():[wc_get_order($id)->get_status(),$listed()]);
 delete_option('mock_kunaki_log'); $r=$f->prepare_for_retry($id);
 t('refund: Retry on an order with every disc refunded sends nothing and says why', is_wp_error($r) && false!==strpos($r->get_error_message(),'has been refunded') && !$log() && ''===$m($id,'_kunaki_submitted'), [$r,$log()]);
 t('refund: that order leaves the Failures page, with a note', !in_array($id,$listed(),true) && ''===$m($id,'_kunaki_fulfillment_exhausted') && false!==strpos($notes($id),'Every Kunaki disc on this order has been refunded'), [$listed(),$notes($id)]);
 // The same for an order the retry cron is retrying: both copies of its disc are refunded.
 list($id,$it)=mkq([$disc=>2,$sticker=>1],'processing'); $cancel_queued();
 $o=wc_get_order($id); $o->update_meta_data('_kunaki_fulfillment_error','Connection timed out'); $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c')); $o->save();
 $rf=refund_line($id,$it[$disc],2);
 t('refund: an order being retried has both copies of its disc refunded and is still listed', !is_wp_error($rf) && 'processing'===wc_get_order($id)->get_status() && in_array($id,$listed(),true), is_wp_error($rf)?$rf->get_error_message():[wc_get_order($id)->get_status(),$listed()]);
 delete_option('mock_kunaki_log'); do_action('kunaki_wc_retry_failed_orders');
 t('refund: the retry cron sends nothing for it', !$log() && ''===$m($id,'_kunaki_submitted'), $log());
 t('refund: and takes it off the Failures page, with a note', !in_array($id,$listed(),true) && ''===$m($id,'_kunaki_fulfillment_error') && false!==strpos($notes($id),'Every Kunaki disc on this order has been refunded'), [$listed(),$notes($id)]);
 break;
case 'retry_killed':
 // A Retry whose process dies while it waits for Kunaki: killed with SIGKILL, like a worker the host stops, so no
 // shutdown code runs. What it had saved by then is all that's left. The order must stay on the Failures page, held,
 // and nothing may send it again automatically, because Kunaki may already have it.
 // The catch-up scenarios leave a long break on record, which would hold the retrying order for a different reason.
 // Put back afterwards: the uninstall checks need it.
 $gap=get_option('kunaki_wc_catch_up_last_gap'); delete_option('kunaki_wc_catch_up_last_gap');
 update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker');
 foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 $fresh=function($id){ WC_Cache_Helper::invalidate_cache_group('orders'); clean_post_cache($id); return wc_get_order($id); };
 $listed=function($id){ return in_array($id,array_map(fn($o)=>$o->get_id(),(new Kunaki_Retry_Queue())->get_failed_orders()),true); };
 // Read from the database: the killed processes write the mock's log, and this process caches options.
 $sent=function(){ global $wpdb; $log=maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='mock_kunaki_log'")); return count(array_filter((array)$log,fn($b)=>false!==strpos($b,'<Order>'))); };
 $failed=function($kind) use($ids,$fresh){
  $id=mk($ids['disc'],0,'processing');
  foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q);
  $o=$fresh($id);
  if('held'===$kind){ $o->update_meta_data('_kunaki_fulfillment_exhausted','yes'); $o->update_meta_data('_kunaki_fulfillment_last_error','Retries exhausted: Kunaki was unreachable.'); $o->update_meta_data('_kunaki_fulfillment_attempts',3); }
  else { $o->update_meta_data('_kunaki_fulfillment_error','Kunaki was unreachable.'); $o->update_meta_data('_kunaki_fulfillment_attempts',1); }
  $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',time()-7200)); $o->save(); return $id; };
 // Priority 1 runs before the mock sees the order; PHP_INT_MAX after it has answered and logged it.
 $kill=function($id,$after){
  $f="add_filter('pre_http_request',function(\$r,\$a,\$u){ if(".($after?'false!==$r&&':'')."false!==strpos(\$u,'kunaki.com')&&false!==strpos((string)(\$a['body']??''),'<Order>')) posix_kill(getmypid(),9); return \$r; },".($after?'PHP_INT_MAX':'1').",3);";
  return trim((string)shell_exec('wp --path=/var/www/html eval '.escapeshellarg($f.' (new Kunaki_Order_Fulfillment())->prepare_for_retry('.$id.'); echo "not killed";').' 2>&1')); };
 $held=function($id) use($fresh,$listed){ $o=$fresh($id); return $listed($id) && 'exhausted'===Kunaki_Order_Fulfillment::get_failure_state($o) && false!==strpos(Kunaki_Order_Fulfillment::get_failure_message($o),'has not recorded a result'); };
 $why=function($id) use($fresh,$listed){ $o=$fresh($id); return [$listed($id),Kunaki_Order_Fulfillment::get_failure_state($o),Kunaki_Order_Fulfillment::get_failure_message($o)]; };
 delete_option('mock_kunaki_log');
 $o1=$failed('held'); $k=$kill($o1,false);
 t('retry killed: before Kunaki got the order, the Retry process really died', 'not killed'!==$k && 0===$sent(), [$k,$sent()]);
 t('retry killed: before Kunaki got it, the held order is still listed, held, saying the Retry has no result', $held($o1), $why($o1));
 // A second Retry while the killed one's lock is still there must write nothing: the hold keeps the killed Retry's
 // start time. A stand-in time on the order shows whether it was saved again.
 $o=$fresh($o1); $o->update_meta_data('_kunaki_fulfillment_failed_at','2000-01-01T00:00:00+00:00'); $o->save(); $before=Kunaki_Order_Fulfillment::get_failure_message($fresh($o1));
 $r=(new Kunaki_Order_Fulfillment())->prepare_for_retry($o1); $o=$fresh($o1);
 t('retry killed: a second Retry while its lock is still there sends nothing, writes nothing, and says a send is under way', is_wp_error($r) && 'in_progress'===$r->get_error_code() && 0===$sent() && '2000-01-01T00:00:00+00:00'===$o->get_meta('_kunaki_fulfillment_failed_at') && $before===Kunaki_Order_Fulfillment::get_failure_message($o), [$r,$sent(),$o->get_meta('_kunaki_fulfillment_failed_at'),$why($o1)]);
 $o2=$failed('held'); $k2=$kill($o2,true);
 t('retry killed: after Kunaki accepted it, the held order is still listed, held, saying the Retry has no result', 1===$sent() && $held($o2), [$k2,$sent(),$why($o2)]);
 $o3=$failed('retrying'); $k3=$kill($o3,true);
 t('retry killed: after Kunaki accepted a retrying order, it is listed and held, not retrying', 2===$sent() && $held($o3), [$k3,$sent(),$why($o3)]);
 // Retry while another process sends a retrying order (the retry cron, say: its lock stands in for it). The order
 // must be left exactly as it was, retrying, or the sender's older copy couldn't clear what Retry wrote.
 global $wpdb;
 $o4=$failed('retrying'); $wpdb->insert($wpdb->options,['option_name'=>"_kunaki_lock_{$o4}",'option_value'=>(string)(time()+300),'autoload'=>'no']);
 $r=(new Kunaki_Order_Fulfillment())->prepare_for_retry($o4); $o=$fresh($o4);
 t('retry killed: Retry while another process sends a retrying order sends nothing and leaves it retrying', is_wp_error($r) && 'in_progress'===$r->get_error_code() && 2===$sent() && 'retrying'===Kunaki_Order_Fulfillment::get_failure_state($o) && 'Kunaki was unreachable.'===$o->get_meta('_kunaki_fulfillment_error') && 1===(int)$o->get_meta('_kunaki_fulfillment_attempts'), [$r,$sent(),$why($o4)]);
 $wpdb->delete($wpdb->options,['option_name'=>"_kunaki_lock_{$o4}"]); $o->update_status('cancelled');
 // Retry on a held order whose product has lost its Kunaki ID: nothing to send. It must not be left saying a Retry was
 // interrupted and to check Kunaki: it is held with the real reason.
 $o5=$failed('held'); $kid=get_post_meta($ids['disc'],Kunaki_Product_Meta::META_KEY,true); delete_post_meta($ids['disc'],Kunaki_Product_Meta::META_KEY);
 $r=(new Kunaki_Order_Fulfillment())->prepare_for_retry($o5); update_post_meta($ids['disc'],Kunaki_Product_Meta::META_KEY,$kid); $o=$fresh($o5);
 t('retry killed: Retry on an order whose product lost its Kunaki ID sends nothing and holds it with that reason', is_wp_error($r) && 'no_kunaki_products'===$r->get_error_code() && 2===$sent() && $listed($o5) && 'exhausted'===Kunaki_Order_Fulfillment::get_failure_state($o) && false!==strpos(Kunaki_Order_Fulfillment::get_failure_message($o),'None of the products on this order has a Kunaki Product ID'), [$r,$sent(),$why($o5)]);
 $o->update_status('cancelled');
 // The killed processes' locks, standing in for their 5-minute expiry.
 foreach([$o1,$o2,$o3] as $id) $wpdb->delete($wpdb->options,['option_name'=>"_kunaki_lock_{$id}"]);
 WC_Cache_Helper::invalidate_cache_group('orders'); do_action('kunaki_wc_retry_failed_orders');
 t('retry killed: the retry cron sends none of them again', 2===$sent() && $held($o1) && $held($o2) && $held($o3), [$sent(),$why($o1),$why($o2),$why($o3)]);
 $r=(new Kunaki_Order_Fulfillment())->prepare_for_retry($o1);
 t('retry killed: once the lock has gone, Retry sends it and it leaves the list', true===$r && 3===$sent() && !$listed($o1), [$r,$sent(),$why($o1)]);
 // A Retry killed after the order's Kunaki ID is saved, as it marks the order sent. WooCommerce deletes the hold in the
 // same save, before it writes "sent", so the order isn't held any more. It has its Kunaki ID, so its box shows it and
 // status sync checks it, and the ID is in its backup sent record, written when Kunaki answered. Before the fix, the next
 // Retry sent it again. Now the next Retry marks it sent from the backup, and sends nothing.
 $o6=$failed('held'); $before=$sent();
 $k6=kill_at_sent('(new Kunaki_Order_Fulfillment())->prepare_for_retry('.$o6.');');
 $backup6=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s","_kunaki_submitted_{$o6}")); $o=$fresh($o6);
 t('retry killed: a Retry killed as it marks the order sent leaves Kunaki\'s ID saved on the order and in its backup sent record', false===strpos($k6,'not killed') && 1===$sent()-$before && $backup6 && $backup6===$o->get_meta('_kunaki_order_id') && ''===$o->get_meta('_kunaki_submitted'), [$k6,$backup6,$sent()-$before,$why($o6)]);
 $wpdb->delete($wpdb->options,['option_name'=>"_kunaki_lock_{$o6}"]); wp_cache_delete('mock_kunaki_log','options'); wp_cache_delete('notoptions','options');
 $r=(new Kunaki_Order_Fulfillment())->prepare_for_retry($o6); $o=$fresh($o6);
 t('retry killed: the next Retry marks it sent with that ID, and sends nothing', true===$r && 1===$sent()-$before && $backup6 && $backup6===$o->get_meta('_kunaki_order_id') && 'yes'===$o->get_meta('_kunaki_submitted') && !$listed($o6), [$r,$backup6,$sent()-$before,$why($o6)]);
 $o->update_status('cancelled');
 // A Retry killed after Kunaki answered, before any of the answer was saved on the order: the backup sent record is all
 // there is. The next Retry marks it sent from there, with what a send saves with the ID, as far as it can be known:
 // whether every item is a Kunaki disc and the address hash, from the order as it is. No send time: a Retry writes no
 // send record, and that is where the send time of a restored order comes from.
 $snap=function($id) use($fresh){ $o=$fresh($id); return ['all_items'=>$o->get_meta('_kunaki_all_items'),'hash'=>$o->get_meta('_kunaki_address_hash'),'submitted_at'=>$o->get_meta('_kunaki_submitted_at')]; };
 $o7=$failed('held'); $before=$sent();
 $k7=kill_at_sent('(new Kunaki_Order_Fulfillment())->prepare_for_retry('.$o7.');',"'_kunaki_all_items'");
 $backup7=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s","_kunaki_submitted_{$o7}")); $o=$fresh($o7); $s7=$snap($o7);
 t('retry killed: a Retry killed before any of Kunaki\'s answer is saved leaves it only in the backup sent record', false===strpos($k7,'not killed') && 1===$sent()-$before && $backup7 && ''===$o->get_meta('_kunaki_order_id') && ''===$o->get_meta('_kunaki_submitted') && ['all_items'=>'','hash'=>'','submitted_at'=>'']===$s7, [$k7,$backup7,$s7,$why($o7)]);
 $wpdb->delete($wpdb->options,['option_name'=>"_kunaki_lock_{$o7}"]); wp_cache_delete('mock_kunaki_log','options'); wp_cache_delete('notoptions','options');
 $r=(new Kunaki_Order_Fulfillment())->prepare_for_retry($o7); $o=$fresh($o7); $s7=$snap($o7);
 t('retry killed: the next Retry marks it sent from the backup, with its all-items flag and address hash, and no send time', true===$r && 1===$sent()-$before && $backup7 && $backup7===$o->get_meta('_kunaki_order_id') && 'yes'===$o->get_meta('_kunaki_submitted') && 'yes'===$s7['all_items'] && Kunaki_Order_Fulfillment::get_address_hash($o)===$s7['hash'] && ''===$s7['submitted_at'], [$r,$backup7,$s7,$sent()-$before,$why($o7)]);
 $o->update_status('cancelled');
 // A Resubmit of an order Kunaki declined, whose address was corrected first, killed as it writes the address hash, after
 // Kunaki answered. The declined send saved the old address's hash. The order marked sent from the backup must have the
 // address the Resubmit sent, so its box doesn't warn that the address changed after the order was sent. Killed at the
 // hash itself: a row the order still has is updated before the new rows are inserted.
 $o8=mk($ids['disc'],0,'processing');
 foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q);
 $o=$fresh($o8); $old8=Kunaki_Order_Fulfillment::get_address_hash($o);
 foreach(['_kunaki_submitted'=>'yes','_kunaki_order_id'=>'KDECL8','_kunaki_order_status'=>'DECLINED','_kunaki_all_items'=>'yes','_kunaki_address_hash'=>$old8] as $mkey=>$mval) $o->update_meta_data($mkey,$mval);
 $o->set_shipping_address_1('2 Corrected St'); $o->save(); $before=$sent();
 $k8=kill_at_sent('(new Kunaki_Order_Fulfillment())->prepare_for_retry('.$o8.');',"'_kunaki_address_hash'");
 $backup8=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s","_kunaki_submitted_{$o8}"));
 $s8=$snap($o8);
 t('retry killed: a Resubmit of a declined order killed as it saves the address hash leaves the new ID only in the backup sent record, and not the hash', false===strpos($k8,'not killed') && 1===$sent()-$before && $backup8 && 'KDECL8'!==$backup8 && ''===$fresh($o8)->get_meta('_kunaki_order_id') && Kunaki_Order_Fulfillment::get_address_hash($fresh($o8))!==$s8['hash'], [$k8,$backup8,$s8,$why($o8)]);
 $wpdb->delete($wpdb->options,['option_name'=>"_kunaki_lock_{$o8}"]); wp_cache_delete('mock_kunaki_log','options'); wp_cache_delete('notoptions','options');
 $r=(new Kunaki_Order_Fulfillment())->prepare_for_retry($o8); $o=$fresh($o8); $s8=$snap($o8);
 ob_start(); (new Kunaki_Order_Fulfillment())->display_kunaki_order_info($o); $box8=ob_get_clean();
 t('retry killed: the next Retry marks it sent from the backup with the corrected address, and its box gives no address warning', true===$r && 1===$sent()-$before && $backup8===$o->get_meta('_kunaki_order_id') && 'yes'===$o->get_meta('_kunaki_submitted') && Kunaki_Order_Fulfillment::get_address_hash($o)===$s8['hash'] && $old8!==$s8['hash'] && false!==strpos($box8,$backup8) && false===strpos($box8,'shipping address was changed'), [$r,$backup8,$old8,$s8,trim(preg_replace('/\s+/',' ',wp_strip_all_tags($box8)))]);
 $o->update_status('cancelled');
 if(false!==$gap) update_option('kunaki_wc_catch_up_last_gap',$gap,false);
 break;
case 'send_killed':
 // An automatic send (the retry cron, or the queued submission after payment) whose process dies while it waits for
 // Kunaki: killed with SIGKILL, like a worker the host stops, so no shutdown code runs. It isn't known whether Kunaki
 // got the order, so nothing may send it again automatically. The next retry cron run holds it, listed, and raises one
 // alert that says to check Kunaki first.
 // The catch-up scenarios leave a long break on record, which would hold the retrying orders for a different reason.
 // Put back afterwards, with the alert settings: the uninstall checks need the one, later scenarios the others.
 $gap=get_option('kunaki_wc_catch_up_last_gap'); delete_option('kunaki_wc_catch_up_last_gap');
 $alert_opts=['kunaki_wc_alerts_enabled','kunaki_wc_alert_email_enabled','kunaki_wc_alert_email_address','kunaki_wc_alert_slack_enabled']; $was=array_map('get_option',array_combine($alert_opts,$alert_opts));
 update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker');
 foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 // No mail server: capture the alert emails. WooCommerce's own order emails go through wp_mail too, so only mail to the alert address counts.
 $GLOBALS['mails']=[];
 add_filter('pre_wp_mail',function($r,$a){ if('ops@example.com'!==($a['to']??'')) return $r; $GLOBALS['mails'][]=$a; return true; },10,2);
 update_option('kunaki_wc_alerts_enabled','yes'); update_option('kunaki_wc_alert_email_enabled','yes'); update_option('kunaki_wc_alert_email_address','ops@example.com'); update_option('kunaki_wc_alert_slack_enabled','no');
 $alert_jobs=fn()=>as_get_scheduled_actions(['hook'=>'kunaki_wc_send_alert','status'=>'pending','per_page'=>-1],'ids');
 foreach($alert_jobs() as $a) ActionScheduler::store()->cancel_action($a);
 $run_alerts=function() use($alert_jobs){ foreach($alert_jobs() as $a) ActionScheduler::runner()->process_action($a,'stage'); };
 $subjects=fn()=>array_map(fn($m)=>$m['subject'],$GLOBALS['mails']);
 $fresh=function($id){ WC_Cache_Helper::invalidate_cache_group('orders'); clean_post_cache($id); return wc_get_order($id); };
 $listed=function($id){ return in_array($id,array_map(fn($o)=>$o->get_id(),(new Kunaki_Retry_Queue())->get_failed_orders()),true); };
 // Read from the database: the killed processes write the mock's log, and this process caches options.
 $sent=function(){ global $wpdb; $log=maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='mock_kunaki_log'")); return count(array_filter((array)$log,fn($b)=>false!==strpos($b,'<Order>'))); };
 // delete_option() leaves the option marked missing in this process's cache. A send from this process would then have
 // the mock read an empty log and write it back over what the killed processes logged.
 $uncache=function(){ wp_cache_delete('mock_kunaki_log','options'); wp_cache_delete('notoptions','options'); };
 $cron=function() use($uncache){ $uncache(); WC_Cache_Helper::invalidate_cache_group('orders'); do_action('kunaki_wc_retry_failed_orders'); };
 $retry=function($id) use($uncache){ $uncache(); return (new Kunaki_Order_Fulfillment())->prepare_for_retry($id); };
 $retrying=function() use($ids,$fresh){
  $id=mk($ids['disc'],0,'processing');
  foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q);
  $o=$fresh($id); $o->update_meta_data('_kunaki_fulfillment_error','Kunaki was unreachable.'); $o->update_meta_data('_kunaki_fulfillment_attempts',1);
  $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',time()-7200)); $o->save(); return $id; };
 $job=function($id){ $q=as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','args'=>['order_id'=>$id],'per_page'=>-1],'ids'); return (int)reset($q); };
 // Runs $code in a second process, killed when the mock has answered and logged the order ($after) or before it sees it.
 $kill=function($code,$after){
  $f="add_filter('pre_http_request',function(\$r,\$a,\$u){ if(".($after?'false!==$r&&':'')."false!==strpos(\$u,'kunaki.com')&&false!==strpos((string)(\$a['body']??''),'<Order>')) posix_kill(getmypid(),9); return \$r; },".($after?'PHP_INT_MAX':'1').",3);";
  return trim((string)shell_exec('wp --path=/var/www/html eval '.escapeshellarg($f.$code.' echo "not killed";').' 2>&1')); };
 // The killed process's lock, standing in for its 5-minute expiry.
 $unlock=function($id){ global $wpdb; $wpdb->delete($wpdb->options,['option_name'=>"_kunaki_lock_{$id}"]); };
 $send_rows=function(){ global $wpdb; return (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_kunaki\\_sending\\_%'"); };
 $interrupted=function($id) use($fresh,$listed){ $o=$fresh($id); return $listed($id) && 'exhausted'===Kunaki_Order_Fulfillment::get_failure_state($o) && false!==strpos(Kunaki_Order_Fulfillment::get_failure_message($o),"stopped before Kunaki's answer was recorded"); };
 $alerted=function($id){ $s="Check Kunaki for order #{$id}"; $m=array_values(array_filter($GLOBALS['mails'],fn($m)=>$s===substr($m['subject'],-strlen($s)))); return 1===count($GLOBALS['mails']) && 1===count($m) && false!==strpos($m[0]['message'],"If Kunaki has it, don't retry") && false!==strpos($m[0]['message'],"If Kunaki doesn't have it, retry"); };
 $why=function($id) use($fresh,$listed,$sent,$subjects){ $o=$fresh($id); return [$sent(),$listed($id),Kunaki_Order_Fulfillment::get_failure_state($o),Kunaki_Order_Fulfillment::get_failure_message($o),$subjects()]; };
 delete_option('mock_kunaki_log');
 $cases=[
  'A' =>['retrying','cron',true,'the retry cron killed after Kunaki accepted a retrying order'],
  'A0'=>['retrying','cron',false,'the retry cron killed before Kunaki got a retrying order'],
  'B' =>['retrying','queue',true,'a queued submission killed after Kunaki accepted a retrying order'],
  'C' =>['new','queue',true,"a new order's queued submission killed after Kunaki accepted it"],
  'D' =>['new','queue',false,"a new order's queued submission killed before Kunaki got it"],
 ];
 $made=[];
 foreach($cases as $c=>[$kind,$sender,$after,$what]){
  $before=$sent(); $GLOBALS['mails']=[];
  if('retrying'===$kind){ $id=$retrying(); if('queue'===$sender){ $fresh($id)->update_status('on-hold'); $fresh($id)->update_status('processing'); } }
  else { $id=mk($ids['disc'],0,'processing'); }
  $k=$kill('cron'===$sender?"do_action('kunaki_wc_retry_failed_orders');":'ActionScheduler::runner()->process_action('.$job($id).',"stage");',$after);
  $unlock($id); $cron(); $run_alerts();
  t("send killed: $what leaves it held and listed, with one alert to check Kunaki first", false===strpos($k,'not killed') && ($after?1:0)===$sent()-$before && $interrupted($id) && $alerted($id), [$k,$why($id)]);
  $made[$c]=$id;
 }
 $before=$sent(); $GLOBALS['mails']=[]; $cron(); $run_alerts();
 t('send killed: the retry cron sends none of them again and raises no second alert', 3===$sent() && $before===$sent() && !$GLOBALS['mails'] && count(array_filter($made,$interrupted))===count($made), [$sent(),$before,$subjects(),array_map($why,$made)]);
 // Retry after the dead send's lock has gone, before any cron run has found it: the send record is read under the lock,
 // so this Retry holds the order and says why, instead of sending it. The next Retry is the admin's informed choice.
 $before=$sent(); $GLOBALS['mails']=[];
 $e=$retrying(); $k=$kill("do_action('kunaki_wc_retry_failed_orders');",true); $unlock($e);
 $r=$retry($e); $run_alerts();
 t('send killed: Retry after the lock has gone, before the cron, holds the order instead of sending it', false===strpos($k,'not killed') && is_wp_error($r) && 'retry_failed'===$r->get_error_code() && 1===$sent()-$before && $interrupted($e) && $alerted($e), [$k,$r,$why($e)]);
 $r=$retry($e);
 t('send killed: and the next Retry sends it', true===$r && 2===$sent()-$before && !$listed($e), [$r,$why($e)]);
 // The alert is raised while the order's lock is held. A job that runs before the lock is gone is put off, then sent once.
 global $wpdb; $GLOBALS['mails']=[];
 $f=mk($ids['disc'],0,'processing'); $k=$kill('ActionScheduler::runner()->process_action('.$job($f).',"stage");',true); $unlock($f); $cron();
 $wpdb->insert($wpdb->options,['option_name'=>"_kunaki_lock_{$f}",'option_value'=>(string)(time()+300),'autoload'=>'no']);
 $run_alerts(); $put_off=[count($GLOBALS['mails']),count($alert_jobs())]; $unlock($f); $run_alerts();
 t('send killed: an alert job that runs while the order is locked is put off, then sent once', false===strpos($k,'not killed') && [0,1]===$put_off && $alerted($f) && !$alert_jobs(), [$k,$put_off,$why($f),count($alert_jobs())]);
 // An order cancelled after its send died: held with the message, so it says what happened if it is reopened, but
 // nothing is alerted about an order that isn't waiting to be sent, and no send record is left behind.
 $GLOBALS['mails']=[];
 $g=mk($ids['disc'],0,'processing'); $k=$kill('ActionScheduler::runner()->process_action('.$job($g).',"stage");',false); $unlock($g);
 $fresh($g)->update_status('cancelled'); $cron(); $run_alerts(); $o=$fresh($g);
 t('send killed: an order cancelled after its send died is held, with no alert and no send record left', false===strpos($k,'not killed') && 'yes'===$o->get_meta('_kunaki_fulfillment_exhausted') && false!==strpos(Kunaki_Order_Fulfillment::get_failure_message($o),"stopped before Kunaki's answer was recorded") && !$GLOBALS['mails'] && 0===$send_rows(), [$k,$why($g),$send_rows()]);
 $before=$sent(); $r=$retry($made['D']);
 t('send killed: once held, Retry sends the order and it leaves the list', true===$r && 1===$sent()-$before && !$listed($made['D']), [$r,$why($made['D'])]);
 // Kunaki answers success with no order ID: it has most likely made the order, and there is no ID to look it up by. Held
 // straight away, with the same alert, and nothing sends it again. The queued submission runs in this process.
 $GLOBALS['mails']=[]; $before=$sent(); update_option('mock_kunaki_mode','no_id');
 $h=mk($ids['disc'],0,'processing'); $uncache(); ActionScheduler::runner()->process_action($job($h),'stage'); $run_alerts();
 $o=$fresh($h); $held=$listed($h) && 'exhausted'===Kunaki_Order_Fulfillment::get_failure_state($o) && false!==strpos(Kunaki_Order_Fulfillment::get_failure_message($o),'sent no Kunaki order ID');
 update_option('mock_kunaki_mode','ok'); $cron(); $run_alerts();
 t('no order ID: a success answer without one holds the order at once, with one alert, and nothing sends it again', 1===$sent()-$before && $held && $alerted($h) && 0===$send_rows(), [$held,$why($h),$send_rows()]);
 // A queued submission killed after the order's Kunaki ID is saved, as it marks the order sent. Kunaki's ID went into the
 // backup sent record when Kunaki answered, so the next retry cron run marks the order sent from it: not held, no alert,
 // and nothing sends it again.
 $GLOBALS['mails']=[]; $before=$sent(); global $wpdb;
 $opt=function($n){ global $wpdb; return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$n)); };
 $m=mk($ids['disc'],0,'processing'); $k=kill_at_sent('ActionScheduler::runner()->process_action('.$job($m).',"stage");'); $o=$fresh($m);
 $left=['id'=>$o->get_meta('_kunaki_order_id'),'sent'=>$o->get_meta('_kunaki_submitted'),'backup'=>$opt("_kunaki_submitted_$m"),'sending'=>(bool)$opt("_kunaki_sending_$m")];
 t('send killed: a send killed as it marks the order sent leaves Kunaki\'s ID in its backup sent record, and its send record', false===strpos($k,'not killed') && 1===$sent()-$before && ''===$left['sent'] && $left['backup'] && $left['sending'], [$k,$left]);
 $unlock($m); $cron(); $run_alerts(); $o=$fresh($m);
 t('send killed: the next retry cron run marks it sent with that ID, not held, with no alert, and sends nothing', $left['backup'] && 'yes'===$o->get_meta('_kunaki_submitted') && $left['backup']===$o->get_meta('_kunaki_order_id') && !$listed($m) && !$GLOBALS['mails'] && !$opt("_kunaki_submitted_$m") && !$opt("_kunaki_sending_$m") && 1===$sent()-$before, [$left,$why($m)]);
 // A queued submission killed after Kunaki answered, before any of the answer was saved on the order: only the backup
 // sent record holds it. The next retry cron run marks the order sent from there, with what the send would have saved
 // with the ID: whether every item is a Kunaki disc and the address hash, from the order as it is, and the time the send
 // started, from its send record.
 $GLOBALS['mails']=[]; $before=$sent();
 $snap=function($id) use($fresh){ $o=$fresh($id); return ['all_items'=>$o->get_meta('_kunaki_all_items'),'hash'=>$o->get_meta('_kunaki_address_hash'),'submitted_at'=>$o->get_meta('_kunaki_submitted_at')]; };
 $m2=mk($ids['disc'],0,'processing'); $k=kill_at_sent('ActionScheduler::runner()->process_action('.$job($m2).',"stage");',"'_kunaki_all_items'"); $o=$fresh($m2);
 $started2=$opt("_kunaki_sending_$m2"); $backup2=$opt("_kunaki_submitted_$m2"); $s2=$snap($m2);
 t('send killed: a send killed before any of Kunaki\'s answer is saved leaves it only in the backup sent record, with its send record', false===strpos($k,'not killed') && 1===$sent()-$before && $backup2 && $started2 && ''===$o->get_meta('_kunaki_order_id') && ''===$o->get_meta('_kunaki_submitted') && ['all_items'=>'','hash'=>'','submitted_at'=>'']===$s2, [$k,$backup2,$started2,$s2]);
 $unlock($m2); $cron(); $run_alerts(); $o=$fresh($m2); $s2=$snap($m2);
 t('send killed: the next retry cron run marks it sent from the backup, with its all-items flag, address hash and send time, and sends nothing', $backup2 && 'yes'===$o->get_meta('_kunaki_submitted') && $backup2===$o->get_meta('_kunaki_order_id') && 'yes'===$s2['all_items'] && Kunaki_Order_Fulfillment::get_address_hash($o)===$s2['hash'] && $started2 && gmdate('c',(int)$started2)===$s2['submitted_at'] && !$listed($m2) && !$GLOBALS['mails'] && !$opt("_kunaki_submitted_$m2") && !$opt("_kunaki_sending_$m2") && 1===$sent()-$before, [$backup2,$started2,$s2,$why($m2)]);
 t('send killed: no send record is left behind', 0===$send_rows(), $send_rows());
 foreach(array_merge(array_values($made),[$e,$f,$h,$m,$m2]) as $x) $fresh($x)->update_status('cancelled');
 foreach($was as $opt=>$v){ if(false===$v) delete_option($opt); else update_option($opt,$v); }
 if(false!==$gap) update_option('kunaki_wc_catch_up_last_gap',$gap,false);
 break;
case 'record_id':
 // An order the plugin is holding, or still retrying, that Kunaki turns out to have. The admin enters its Kunaki order
 // ID on the order page. Kunaki is asked about that ID first. Then the order is marked sent, so nothing sends it again
 // and status sync takes over. An ID that isn't confirmed changes nothing.
 global $wpdb; $M=\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()?'8':'7';
 // The catch-up scenarios leave a long break on record, which would hold the retrying order for a different reason.
 $gap=get_option('kunaki_wc_catch_up_last_gap'); delete_option('kunaki_wc_catch_up_last_gap');
 // Each hold here raises an alert. Off, so no alert job is left queued for a later scenario.
 $alerts_were=get_option('kunaki_wc_alerts_enabled'); update_option('kunaki_wc_alerts_enabled','no');
 update_option('mock_kunaki_mode','ok'); update_option('mock_kunaki_status','PROCESSING'); delete_option('mock_kunaki_tracking'); delete_option('mock_kunaki_unknown_ids'); delete_option('kunaki_wc_circuit_breaker');
 foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q);
 // The order note carries the name of the admin who entered the ID.
 wp_set_current_user(1);
 $GLOBALS['mails']=[]; add_filter('pre_wp_mail',function($r,$a){ $GLOBALS['mails'][]=$a; return true; },10,2);
 $fresh=function($id){ WC_Cache_Helper::invalidate_cache_group('orders'); clean_post_cache($id); return wc_get_order($id); };
 $listed=function($id){ return in_array($id,array_map(fn($o)=>$o->get_id(),(new Kunaki_Retry_Queue())->get_failed_orders()),true); };
 // Read from the database: a killed process writes the mock's log too, and this process caches options.
 $sent=function(){ global $wpdb; $log=maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='mock_kunaki_log'")); return count(array_filter((array)$log,fn($b)=>false!==strpos($b,'<Order>'))); };
 // delete_option() leaves the option marked missing in this process's cache. A request from this process would then have
 // the mock read an empty log and write it back over what was logged before.
 $uncache=function(){ wp_cache_delete('mock_kunaki_log','options'); wp_cache_delete('notoptions','options'); };
 $queue=function() use($uncache){ $uncache(); run_queue(); };
 $cron=function() use($uncache){ $uncache(); WC_Cache_Helper::invalidate_cache_group('orders'); do_action('kunaki_wc_retry_failed_orders'); };
 $rows=function($id){ global $wpdb; return $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name IN (%s,%s,%s,%s) ORDER BY option_name","_kunaki_failed_{$id}","_kunaki_lock_{$id}","_kunaki_sending_{$id}","_kunaki_submitted_{$id}")); };
 // Kunaki order IDs nothing else on the site has: the mock's own (KUN1, KUN2, ...) start again in every scenario.
 $n=0; $kid=function() use(&$n,$M){ return $M.str_pad((string)++$n,5,'0',STR_PAD_LEFT); };
 // true, or the code of the reason nothing was recorded.
 $rec=function($id,$k) use($uncache){ $uncache(); $r=(new Kunaki_Order_Fulfillment())->record_kunaki_order_id($id,$k); return is_wp_error($r)?$r->get_error_code():$r; };
 $state=function($id) use($fresh){ return Kunaki_Order_Fulfillment::get_failure_state($fresh($id)); };
 $is_sent=function($id,$k) use($fresh,$rows,$listed){ $o=$fresh($id); return 'yes'===$o->get_meta('_kunaki_submitted') && $k===(string)$o->get_meta('_kunaki_order_id') && null===Kunaki_Order_Fulfillment::get_failure_state($o) && []===$rows($id) && !$listed($id); };
 $why=function($id) use($fresh,$rows,$listed,$sent){ $o=$fresh($id); return [$sent(),$o->get_status(),$o->get_meta('_kunaki_submitted'),$o->get_meta('_kunaki_order_id'),Kunaki_Order_Fulfillment::get_failure_state($o),$rows($id),$listed($id)]; };
 $meta=function($id) use($fresh){ $m=[]; foreach($fresh($id)->get_meta_data() as $d){ $m[$d->key]=$d->value; } ksort($m); return $m; };
 // Held because Kunaki answered success with no order ID: it most likely has the order.
 $held=function() use($ids,$queue){ update_option('mock_kunaki_mode','no_id'); $id=mk($ids['disc'],0,'processing'); $o=wc_get_order($id); $o->set_billing_email('shopper@example.test'); $o->save(); $queue(); update_option('mock_kunaki_mode','ok'); return $id; };
 $bounce=function($id) use($fresh,$queue){ $fresh($id)->update_status('on-hold'); $fresh($id)->update_status('processing'); $queue(); };
 delete_option('mock_kunaki_log');

 // 1. The usual case.
 $a=$held(); $ka=$kid(); $before=$sent(); $was_held='exhausted'===$state($a)&&$listed($a); $r=$rec($a," $ka "); $o=$fresh($a);
 t('record_id: a held order is marked sent under the ID Kunaki confirmed, and nothing is sent', $was_held && true===$r && $is_sent($a,$ka) && 'yes'===$o->get_meta('_kunaki_all_items') && ''!==(string)$o->get_meta('_kunaki_address_hash') && $before===$sent(), [$was_held,$r,$why($a)]);
 // Left for status sync, which skips an order whose saved status is the one Kunaki reports.
 t("record_id: Kunaki's status is not saved with it", ''===(string)$o->get_meta('_kunaki_order_status'), $o->get_meta('_kunaki_order_status'));
 $by=''; foreach(wc_get_order_notes(['order_id'=>$a,'type'=>'internal']) as $q){ if(false!==strpos($q->content,"Kunaki order ID {$ka} was entered by hand and confirmed with Kunaki")) $by=$q->added_by; }
 t('record_id: an order note names the ID and the admin who entered it', 'admin'===$by, [$by,array_map(fn($q)=>$q->content,wc_get_order_notes(['order_id'=>$a,'type'=>'internal']))]);
 $bounce($a);
 t('record_id: after that, On hold and back to Processing sends nothing', $before===$sent() && $is_sent($a,$ka), $why($a));
 $GLOBALS['mails']=[]; update_option('mock_kunaki_status','SHIPPED'); update_option('mock_kunaki_tracking',['type'=>'UPS','id'=>'1Z999AA10123456784']);
 (new Kunaki_Order_Status_Sync())->sync_all_pending_orders();
 update_option('mock_kunaki_status','PROCESSING'); delete_option('mock_kunaki_tracking');
 $all=implode("\n",array_map(fn($m)=>(string)$m['message'],$GLOBALS['mails']));
 t('record_id: the next status sync emails the tracking code and completes the order', false!==strpos($all,'Carrier: UPS, Tracking: 1Z999AA10123456784') && 'completed'===$fresh($a)->get_status(), [$fresh($a)->get_status(),array_map(fn($m)=>$m['subject'],$GLOBALS['mails'])]);

 // 2. IDs that aren't recorded. $c stands for another order's ID, on an order that is no longer open.
 $b=$held(); $before=$sent(); $was=$meta($b); $kb=$kid(); $kc=$kid();
 $c=mk($ids['disc']); $oc=wc_get_order($c); $oc->update_meta_data('_kunaki_order_id',$kc); $oc->update_meta_data('_kunaki_submitted','yes'); $oc->save(); $oc->update_status('cancelled');
 update_option('mock_kunaki_unknown_ids',[$kb]); $r=$rec($b,$kb); delete_option('mock_kunaki_unknown_ids');
 t('record_id: an ID Kunaki has no order for is refused', 'not_confirmed'===$r, $r);
 $r=[$rec($b,$ka),$rec($b,$kc)];
 t("record_id: another order's ID is refused, whatever that order's status (completed, cancelled)", ['id_in_use','id_in_use']===$r, $r);
 update_option('mock_kunaki_status','DECLINED'); $r=$rec($b,$kb); update_option('mock_kunaki_status','PROCESSING');
 t('record_id: the ID of an order Kunaki declined is refused', 'declined'===$r, $r);
 $wpdb->insert($wpdb->options,['option_name'=>"_kunaki_lock_{$b}",'option_value'=>(string)(time()+300),'autoload'=>'no']); $r=$rec($b,$kb); $locked=$rows($b); $wpdb->delete($wpdb->options,['option_name'=>"_kunaki_lock_{$b}"]);
 t("record_id: nothing is recorded while another process holds the order's lock, and that lock is left alone", 'in_progress'===$r && ["_kunaki_lock_{$b}"]===$locked, [$r,$locked]);
 update_option('mock_kunaki_mode','down'); $r=$rec($b,$kb); update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker');
 t('record_id: nothing is recorded while Kunaki cannot be reached', 'not_confirmed'===$r, $r);
 $r=[$rec($b,'12<b>'),$rec($b,''),$rec($b,'0')];
 t('record_id: something that is not an ID is refused', ['invalid_kunaki_id','invalid_kunaki_id','invalid_kunaki_id']===$r, $r);
 // The saved password can't be decrypted, as after a change of salts. Reading it is what sets the flag, so the flag starts
 // off here: the first click must not ask Kunaki either. The stored value is put back as it was.
 $asked=function(){ global $wpdb; $log=maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='mock_kunaki_log'")); return count(array_filter((array)$log,fn($q)=>0===strpos($q,'<OrderStatus>'))); };
 $pw=$wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='kunaki_wc_password'");
 $wpdb->update($wpdb->options,['option_value'=>base64_encode(random_bytes(48))],['option_name'=>'kunaki_wc_password']); wp_cache_flush(); delete_option('kunaki_wc_decrypt_failed');
 $n=$asked(); $r=$rec($b,$kb); $flag=get_option('kunaki_wc_decrypt_failed'); $n2=$asked();
 $wpdb->update($wpdb->options,['option_value'=>$pw],['option_name'=>'kunaki_wc_password']); wp_cache_flush(); $back=kunaki_wc_get_password();
 t("record_id: Kunaki is not asked about an ID while the saved password can't be decrypted", 'kunaki_credentials_invalid'===$r && 'yes'===$flag && $n===$n2 && 'S3cret-Stage-Pw!'===$back && 'yes'!==get_option('kunaki_wc_decrypt_failed'), [$r,$flag,$n,$n2,$back,get_option('kunaki_wc_decrypt_failed')]);
 t('record_id: none of those changed the order or sent it', $was===$meta($b) && []===$rows($b) && 'exhausted'===$state($b) && $listed($b) && $before===$sent(), [$why($b),array_diff_assoc(array_map('serialize',$meta($b)),array_map('serialize',$was))]);
 update_option('mock_kunaki_unknown_ids',[$kb]); for($i=0;$i<8;$i++) $rec($b,$kb); delete_option('mock_kunaki_unknown_ids'); $cb=(new Kunaki_Circuit_Breaker())->get_state();
 t('record_id: eight wrong IDs in a row leave the circuit closed', 'closed'===$cb['state'], $cb);

 // 3. Stopped after Kunaki confirmed the ID and before the order was saved: only the backup "sent" record is there.
 $wpdb->insert($wpdb->options,['option_name'=>"_kunaki_submitted_{$b}",'option_value'=>$kb,'autoload'=>'no']); $uncache(); $r=(new Kunaki_Order_Fulfillment())->prepare_for_retry($b);
 t('record_id: an order left with only its backup "sent" record is marked sent by a Retry, not sent again', true===$r && $is_sent($b,$kb) && $before===$sent(), [$r,$why($b)]);

 // 4. The write that marks the order sent is lost, the way a database error loses it: nothing throws.
 // $GLOBALS['rl'] names the order meta key whose writes are lost. Empty, none are.
 $g=$held(); $before=$sent(); $kg=$kid(); $GLOBALS['rl']='_kunaki_submitted';
 add_filter('query',function($q){ $k=$GLOBALS['rl']??''; return ''!==$k&&preg_match('/^\s*(INSERT|UPDATE)/i',$q)&&(false!==strpos($q,'postmeta')||false!==strpos($q,'wc_orders_meta'))&&false!==strpos($q,"'{$k}'")?'':$q; });
 $r=$rec($g,$kg); $kept=$rows($g); $GLOBALS['rl']='';
 t('record_id: when the save is lost, the answer says so and the ID stays in the backup "sent" record', 'save_failed'===$r && ["_kunaki_submitted_{$g}"]===$kept && 'yes'!==$fresh($g)->get_meta('_kunaki_submitted'), [$r,$kept,$why($g)]);
 $r=$rec($g,$kg);
 t('record_id: a second click with the same ID then records it', true===$r && $is_sent($g,$kg) && $before===$sent(), [$r,$why($g)]);

 // 4b. The write of the Kunaki order ID is the one that is lost. Marked sent without it, the order would leave the Failures
 // page and lose its Kunaki box, with the ID in a record that nothing reads. So the ID is saved first: the order stays held.
 $h=$held(); $before=$sent(); $kh=$kid(); $GLOBALS['rl']='_kunaki_order_id';
 $r=$rec($h,$kh); $kept=$rows($h); $GLOBALS['rl']=''; $o=$fresh($h);
 ob_start(); (new Kunaki_Order_Fulfillment())->display_kunaki_order_info($o); $box=ob_get_clean();
 t('record_id: when the write of the ID itself is lost, the order is not marked sent: it stays held and listed, with the field on its page and the ID in the backup "sent" record', 'save_failed'===$r && ["_kunaki_submitted_{$h}"]===$kept && 'yes'!==$o->get_meta('_kunaki_submitted') && 'exhausted'===$state($h) && $listed($h) && false!==strpos($box,'kunaki-record-id'), [$r,$kept,$why($h),trim(preg_replace('/\s+/',' ',strip_tags($box)))]);
 $r=$rec($h,$kh);
 t('record_id: a second click then records that ID', true===$r && $is_sent($h,$kh) && $before===$sent(), [$r,$why($h)]);

 // 4c. IDs the query for other orders does not see by itself: one that is only in another order's backup "sent" record
 // (Kunaki accepted that order, and it could not be saved), and one on an order in the trash, which can be restored.
 $km=$kid(); $om=mk($ids['disc']); $wpdb->insert($wpdb->options,['option_name'=>"_kunaki_submitted_{$om}",'option_value'=>$km,'autoload'=>'no']);
 $kt=$kid(); $ot=mk($ids['disc']); $o=wc_get_order($ot); $o->update_meta_data('_kunaki_order_id',$kt); $o->update_meta_data('_kunaki_submitted','yes'); $o->save(); $o->delete(false);
 // The code and the message of the reason nothing was recorded.
 $says=function($id,$k) use($uncache){ $uncache(); $r=(new Kunaki_Order_Fulfillment())->record_kunaki_order_id($id,$k); return is_wp_error($r)?$r->get_error_code().': '.$r->get_error_message():'recorded'; };
 $h1=$held(); $h2=$held();
 $r=$says($h1,$km);
 t('record_id: an ID that is only in another order\'s backup "sent" record is refused, and the answer names that order', 0===strpos($r,'id_in_use: ') && false!==strpos($r,"order #{$om},") && 'exhausted'===$state($h1) && []===$rows($h1), [$r,$why($h1)]);
 $r=$says($h2,$kt);
 t('record_id: the ID of an order in the trash is refused, and the answer names that order', 'trash'===$fresh($ot)->get_status() && 0===strpos($r,'id_in_use: ') && false!==strpos($r,"order #{$ot},") && 'exhausted'===$state($h2) && []===$rows($h2), [$fresh($ot)->get_status(),$r,$why($h2)]);

 // 5. Recorded while On hold, then moved back to Processing. Unrecorded, a held order isn't sent by that move either
 // (held_status_change); recorded, it is marked sent, and the move leaves it so.
 $i=$held(); $fresh($i)->update_status('on-hold'); $before=$sent(); $ki=$kid(); $r=$rec($i,$ki); $fresh($i)->update_status('processing'); $queue();
 t('record_id: an ID recorded while the order is On hold keeps the move back to Processing from sending it', true===$r && $is_sent($i,$ki) && $before===$sent(), [$r,$why($i)]);

 // 6. A retrying order, due for its next attempt. The retry cron runs while Kunaki is being asked about the ID, and again after.
 $j=mk($ids['disc'],0,'processing'); foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q);
 $o=$fresh($j); $o->update_meta_data('_kunaki_fulfillment_error','cURL error 28: Operation timed out'); $o->update_meta_data('_kunaki_fulfillment_attempts',1); $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',time()-7200)); $o->save();
 $before=$sent(); $kj=$kid(); $ran=0; $GLOBALS['rd']=function() use(&$ran,$cron){ $ran++; $cron(); };
 add_filter('pre_http_request',function($r,$a,$u){ if(!empty($GLOBALS['rd'])&&false!==strpos($u,'kunaki.com')&&0===strpos((string)($a['body']??''),'<OrderStatus>')){ $f=$GLOBALS['rd']; $GLOBALS['rd']=null; $f(); } return $r; },5,3);
 $r=$rec($j,$kj); $cron();
 t('record_id: the retry cron, run while Kunaki is asked about the ID and again after, does not send a retrying order', 1===$ran && true===$r && $is_sent($j,$kj) && $before===$sent(), [$ran,$r,$why($j)]);

 // 7. A queued submission killed after Kunaki accepted the order (SIGKILL, like a worker the host stops). The retry cron
 // holds it. The admin finds it in their Kunaki account and records its ID: one Kunaki order, for good.
 $k=mk($ids['disc'],0,'processing'); $before=$sent(); $q=as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','args'=>['order_id'=>$k],'per_page'=>-1],'ids');
 $f="add_filter('pre_http_request',function(\$r,\$a,\$u){ if(false!==\$r&&false!==strpos(\$u,'kunaki.com')&&false!==strpos((string)(\$a['body']??''),'<Order>')) posix_kill(getmypid(),9); return \$r; },PHP_INT_MAX,3);";
 $out=trim((string)shell_exec('wp --path=/var/www/html eval '.escapeshellarg($f.'ActionScheduler::runner()->process_action('.(int)reset($q).',"stage"); echo "not killed";').' 2>&1'));
 // The killed process's lock, standing in for its 5-minute expiry.
 $wpdb->delete($wpdb->options,['option_name'=>"_kunaki_lock_{$k}"]); $cron();
 $interrupted='exhausted'===$state($k) && false!==strpos(Kunaki_Order_Fulfillment::get_failure_message($fresh($k)),'Enter its Kunaki order ID on the order page instead');
 $kk=$kid(); $r=$rec($k,$kk); $bounce($k); $cron();
 t("record_id: an order whose send was killed after Kunaki accepted it is held with the new advice, recorded, and never sent again", false===strpos($out,'not killed') && $interrupted && true===$r && $is_sent($k,$kk) && 1===$sent()-$before, [$out,$interrupted,$r,$why($k)]);

 // 8. The ID was saved on the order and the "sent" flag lost: the order's own ID is not "another order's".
 $x=$held(); $kx=$kid(); $o=$fresh($x); $o->update_meta_data('_kunaki_order_id',$kx); $o->save(); $before=$sent(); $r=$rec($x,$kx);
 t('record_id: an order that already carries the ID without being marked sent can record it', true===$r && $is_sent($x,$kx) && $before===$sent(), [$r,$why($x)]);

 // 9. A wrong ID was recorded and that order shipped: the customer has its tracking code, and the order is completed. The ID
 // is then changed with the command the README gives, read from the README so that the documented steps are the tested ones.
 $w=$held(); $kw=$kid(); $kr=$kid(); $before=$sent(); $r=$rec($w,$kw);
 $GLOBALS['mails']=[]; update_option('mock_kunaki_status','SHIPPED'); update_option('mock_kunaki_tracking',['type'=>'UPS','id'=>'1ZWRONG0000000001']); $uncache(); (new Kunaki_Order_Status_Sync())->sync_all_pending_orders();
 $all=implode("\n",array_map(fn($m)=>(string)$m['message'],$GLOBALS['mails'])); $shipped_wrong=true===$r && false!==strpos($all,'Tracking: 1ZWRONG0000000001') && 'completed'===$fresh($w)->get_status();
 $cmd=preg_match('/^\s*wp eval \'(\$order = wc_get_order\( 123 \);.+)\'\s*$/m',(string)file_get_contents('/src/README.md'),$m)?$m[1]:'';
 // In a function of its own: the command's variables are not this scenario's.
 if(''!==$cmd){ (function($php){ eval($php); })(str_replace(['wc_get_order( 123 )','"567129"'],["wc_get_order( {$w} )",'"'.$kr.'"'],$cmd)); }
 $o=$fresh($w); $changed=''!==$cmd && $kr===(string)$o->get_meta('_kunaki_order_id') && 'yes'===$o->get_meta('_kunaki_submitted') && ''===(string)$o->get_meta('_kunaki_order_status') && ''===(string)$o->get_meta('_kunaki_tracking_id');
 // Back to Processing, so status sync looks at it again. It is marked sent, so the move sends nothing.
 $fresh($w)->update_status('processing'); $queue();
 $GLOBALS['mails']=[]; update_option('mock_kunaki_tracking',['type'=>'UPS','id'=>'1ZRIGHT0000000002']); $uncache(); (new Kunaki_Order_Status_Sync())->sync_all_pending_orders();
 update_option('mock_kunaki_status','PROCESSING'); delete_option('mock_kunaki_tracking');
 $all=implode("\n",array_map(fn($m)=>(string)$m['message'],$GLOBALS['mails'])); $o=$fresh($w);
 t("record_id: a wrong ID changed with the README's command sends nothing, and the next sync emails the right order's tracking code", $shipped_wrong && $changed && $before===$sent() && false!==strpos($all,'Tracking: 1ZRIGHT0000000002') && false===strpos($all,'1ZWRONG') && 'completed'===$o->get_status() && $kr===(string)$o->get_meta('_kunaki_order_id') && '1ZRIGHT0000000002'===(string)$o->get_meta('_kunaki_tracking_id'), [$shipped_wrong,$changed,$cmd,$why($w),$o->get_meta('_kunaki_tracking_id'),array_map(fn($m)=>$m['subject'],$GLOBALS['mails'])]);

 foreach([$a,$b,$g,$h,$h1,$h2,$om,$i,$j,$k,$x,$w] as $y) $fresh($y)->update_status('cancelled');
 // Nothing of 4c is left for a later scenario: not the made-up backup record, and not the order in the trash.
 $wpdb->delete($wpdb->options,['option_name'=>"_kunaki_submitted_{$om}"]); $fresh($ot)->delete(true);
 wp_set_current_user(0);
 if(false===$alerts_were) delete_option('kunaki_wc_alerts_enabled'); else update_option('kunaki_wc_alerts_enabled',$alerts_were);
 if(false!==$gap) update_option('kunaki_wc_catch_up_last_gap',$gap,false);
 break;
case 'record_held':
 // One held order for the order-screen checks (record_screen() in run.py), which read it from stage_record_order.
 $alerts_were=get_option('kunaki_wc_alerts_enabled'); update_option('kunaki_wc_alerts_enabled','no');
 delete_option('kunaki_wc_circuit_breaker'); delete_option('mock_kunaki_unknown_ids'); update_option('mock_kunaki_status','PROCESSING'); update_option('mock_kunaki_mode','no_id');
 $id=mk($ids['disc'],0,'processing'); wp_cache_delete('mock_kunaki_log','options'); wp_cache_delete('notoptions','options'); run_queue(); update_option('mock_kunaki_mode','ok');
 update_option('stage_record_order',['id'=>$id,'url'=>wc_get_order($id)->get_edit_order_url()]);
 if(false===$alerts_were) delete_option('kunaki_wc_alerts_enabled'); else update_option('kunaki_wc_alerts_enabled',$alerts_were);
 break;
case 'held_status_change':
 // A held order waits for a person. Moved On hold and back to Processing, or Completed and back, it is queued like any
 // other order, and the queued submission leaves it as it is, with a private note saying why: only Retry sends it. One
 // order of each kind of hold.
 global $wpdb;
 // A long break left on record by the catch-up scenarios would hold the retrying order as one that waited through it.
 $gap=get_option('kunaki_wc_catch_up_last_gap'); delete_option('kunaki_wc_catch_up_last_gap');
 $alerts_were=get_option('kunaki_wc_alerts_enabled'); update_option('kunaki_wc_alerts_enabled','no');
 update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker');
 foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q);
 $fresh=function($id){ WC_Cache_Helper::invalidate_cache_group('orders'); clean_post_cache($id); return wc_get_order($id); };
 $listed=function($id){ return in_array($id,array_map(fn($o)=>$o->get_id(),(new Kunaki_Retry_Queue())->get_failed_orders()),true); };
 $sent=function(){ global $wpdb; $log=maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='mock_kunaki_log'")); return count(array_filter((array)$log,fn($b)=>false!==strpos($b,'<Order>'))); };
 $uncache=function(){ wp_cache_delete('mock_kunaki_log','options'); wp_cache_delete('notoptions','options'); };
 $queue=function() use($uncache){ $uncache(); run_queue(); };
 $cron=function() use($uncache){ $uncache(); WC_Cache_Helper::invalidate_cache_group('orders'); do_action('kunaki_wc_retry_failed_orders'); };
 $cancel_jobs=function(){ foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q); };
 $notes=function($id){ return count(array_filter(wc_get_order_notes(['order_id'=>$id,'type'=>'internal']),fn($n)=>false!==strpos($n->content,'This order was not sent to Kunaki: it is held, waiting for you.'))); };
 $held=function($id) use($fresh,$listed){ $o=$fresh($id); return 'yes'!==$o->get_meta('_kunaki_submitted') && 'exhausted'===Kunaki_Order_Fulfillment::get_failure_state($o) && $listed($id); };
 $why=function($id) use($fresh,$listed,$sent,$notes){ $o=$fresh($id); return [$sent(),$o->get_status(),$o->get_meta('_kunaki_submitted'),$o->get_meta('_kunaki_order_id'),Kunaki_Order_Fulfillment::get_failure_state($o),Kunaki_Order_Fulfillment::get_failure_message($o),$listed($id),$notes($id)]; };
 $move=function($id,$via) use($fresh,$queue){ $fresh($id)->update_status($via); $fresh($id)->update_status('processing'); $queue(); };
 delete_option('mock_kunaki_log');

 $made=[];
 // Kunaki answered success with no order ID: it most likely has the order.
 update_option('mock_kunaki_mode','no_id'); $made['no_id']=mk($ids['disc'],0,'processing'); $queue(); update_option('mock_kunaki_mode','ok');
 // An automatic send that died while it waited for Kunaki left its record.
 $id=mk($ids['disc'],0,'processing'); $wpdb->insert($wpdb->options,['option_name'=>"_kunaki_sending_{$id}",'option_value'=>(string)(time()-900),'autoload'=>'no']); $queue(); $made['interrupted']=$id;
 // Its last automatic attempt failed.
 $id=mk($ids['disc'],0,'processing'); $cancel_jobs(); $o=$fresh($id); $o->update_meta_data('_kunaki_fulfillment_error','Connection timed out'); $o->update_meta_data('_kunaki_fulfillment_attempts',2); $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',time()-DAY_IN_SECONDS)); $o->save();
 update_option('mock_kunaki_mode','down'); $cron(); update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker'); $made['exhausted']=$id;
 // Paid while the plugin was inactive, more than a day ago.
 $id=mk($ids['disc'],0,'processing'); $cancel_jobs(); (new Kunaki_Order_Fulfillment())->record_missed_order($fresh($id),true); $made['waited']=$id;
 // No Kunaki shipping choice.
 $made['no_shipping']=mk($ids['disc'],0,'processing',false); $queue();
 $all_held=array_filter($made,$held);
 t('held_status_change: one order of each kind of hold is held and listed', count($all_held)===count($made), array_map($why,$made));

 $before=$sent(); $attention=did_action('kunaki_wc_order_needs_attention');
 foreach($made as $kind=>$id){
  $move($id,'on-hold');
  t("held_status_change: $kind: On hold and back to Processing does not send it, and leaves it held with one note saying so", $before===$sent() && $held($id) && 1===$notes($id), $why($id));
 }
 $move($made['waited'],'completed');
 t('held_status_change: waited: Completed and back to Processing does not send it either, and adds a second note', $before===$sent() && $held($made['waited']) && 2===$notes($made['waited']), $why($made['waited']));
 t('held_status_change: no move raises an alert, not even for the order held for its shipping', $attention===did_action('kunaki_wc_order_needs_attention'), [$attention,did_action('kunaki_wc_order_needs_attention')]);
 $cron();
 t('held_status_change: the retry cron sends none of them after the moves', $before===$sent() && count(array_filter($made,$held))===count($made), array_map($why,$made));

 // Retry is how a held order is sent: once.
 foreach(['exhausted','no_shipping'] as $kind){
  $id=$made[$kind]; $b=$sent(); $uncache(); $r=(new Kunaki_Order_Fulfillment())->prepare_for_retry($id); $o=$fresh($id);
  t("held_status_change: $kind: Retry sends it once and it is marked sent", true===$r && 1===$sent()-$b && 'yes'===$o->get_meta('_kunaki_submitted') && ''!==(string)$o->get_meta('_kunaki_order_id') && !$listed($id), [$r,$why($id)]);
 }

 // A held order Kunaki has, whose save was lost: its backup "sent" record marks it sent on the move, and nothing is sent.
 update_option('mock_kunaki_mode','no_id'); $bk=mk($ids['disc'],0,'processing'); $queue(); update_option('mock_kunaki_mode','ok');
 $wpdb->insert($wpdb->options,['option_name'=>"_kunaki_submitted_{$bk}",'option_value'=>'KUNBACKUP1','autoload'=>'no']);
 $b=$sent(); $move($bk,'on-hold'); $o=$fresh($bk);
 t('held_status_change: a held order with a backup "sent" record is marked sent from it on the move, with nothing sent and no "held" note', $b===$sent() && 'yes'===$o->get_meta('_kunaki_submitted') && 'KUNBACKUP1'===$o->get_meta('_kunaki_order_id') && !$listed($bk) && 0===$notes($bk), $why($bk));

 foreach(array_merge(array_values($made),[$bk]) as $y) $fresh($y)->update_status('cancelled');
 $wpdb->delete($wpdb->options,['option_name'=>"_kunaki_submitted_{$bk}"]);
 if(false===$alerts_were) delete_option('kunaki_wc_alerts_enabled'); else update_option('kunaki_wc_alerts_enabled',$alerts_were);
 if(false!==$gap) update_option('kunaki_wc_catch_up_last_gap',$gap,false);
 break;
case 'held_screen_orders':
 // Two held orders for the real-screen checks (held_screen() in run.py), which read them from stage_held_orders: one
 // Kunaki most likely has (no order ID in its answer), and one paid while the plugin was inactive.
 $alerts_were=get_option('kunaki_wc_alerts_enabled'); update_option('kunaki_wc_alerts_enabled','no');
 delete_option('kunaki_wc_circuit_breaker'); update_option('mock_kunaki_mode','no_id');
 $a=mk($ids['disc'],0,'processing'); wp_cache_delete('mock_kunaki_log','options'); wp_cache_delete('notoptions','options'); run_queue(); update_option('mock_kunaki_mode','ok');
 $b=mk($ids['disc'],0,'processing'); foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q);
 (new Kunaki_Order_Fulfillment())->record_missed_order(wc_get_order($b),true);
 update_option('stage_held_orders',['no_id'=>['id'=>$a,'url'=>wc_get_order($a)->get_edit_order_url()],'waited'=>['id'=>$b,'url'=>wc_get_order($b)->get_edit_order_url()]]);
 if(false===$alerts_were) delete_option('kunaki_wc_alerts_enabled'); else update_option('kunaki_wc_alerts_enabled',$alerts_were);
 break;
case 'save_lost':
 // A database write that fails returns false from $wpdb, and WooCommerce's save() and save_meta_data() carry on as if it
 // had worked: nothing throws. A `query` filter returning '' stands in for that error, for the order meta key named in
 // $GLOBALS['sl'], armed once Kunaki has answered the order request. The order's state must still be found: listed, held,
 // or known to be sent, and never sent to Kunaki twice.
 $gap=get_option('kunaki_wc_catch_up_last_gap'); delete_option('kunaki_wc_catch_up_last_gap');
 $alert_opts=['kunaki_wc_alerts_enabled','kunaki_wc_alert_email_enabled','kunaki_wc_alert_email_address','kunaki_wc_alert_slack_enabled']; $was=array_map('get_option',array_combine($alert_opts,$alert_opts));
 update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker');
 foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 $GLOBALS['mails']=[];
 add_filter('pre_wp_mail',function($r,$a){ if('ops@example.com'!==($a['to']??'')) return $r; $GLOBALS['mails'][]=$a; return true; },10,2);
 update_option('kunaki_wc_alerts_enabled','yes'); update_option('kunaki_wc_alert_email_enabled','yes'); update_option('kunaki_wc_alert_email_address','ops@example.com'); update_option('kunaki_wc_alert_slack_enabled','no');
 $alert_jobs=fn()=>as_get_scheduled_actions(['hook'=>'kunaki_wc_send_alert','status'=>'pending','per_page'=>-1],'ids');
 foreach($alert_jobs() as $a) ActionScheduler::store()->cancel_action($a);
 $run_alerts=function() use($alert_jobs){ foreach($alert_jobs() as $a) ActionScheduler::runner()->process_action($a,'stage'); };
 // The fault: key (a quoted meta key, or a prefix), once (disarm after the first hit), backup (the backup failure record's insert fails too).
 $GLOBALS['sl']=null; $GLOBALS['sl_reject']=false;
 add_filter('query',function($q){
  $f=&$GLOBALS['sl']; if(!$f||empty($f['armed'])||!preg_match('/^\s*(INSERT|UPDATE)/i',$q)) return $q;
  if((false!==strpos($q,'postmeta')||false!==strpos($q,'wc_orders_meta'))&&false!==strpos($q,$f['key'])){ $f['hits']=($f['hits']??0)+1; if(!empty($f['once'])) $f['armed']=false; return ''; }
  if(!empty($f['backup'])&&false!==strpos($q,"'_kunaki_failed_")) return '';
  return $q; });
 // Kunaki turns the order away (after the mock, which would accept it), and the answer arms the fault.
 add_filter('pre_http_request',function($r,$a,$u){
  if(false===strpos($u,'kunaki.com')||false===strpos((string)($a['body']??''),'<Order>')) return $r;
  if($GLOBALS['sl']&&!empty($GLOBALS['sl']['on_answer'])) $GLOBALS['sl']['armed']=true;
  return $GLOBALS['sl_reject'] ? ['headers'=>[],'body'=>'<Response><ErrorCode>500</ErrorCode><ErrorText>Invalid product</ErrorText></Response>','response'=>['code'=>200,'message'=>'OK'],'cookies'=>[],'filename'=>null] : $r; },99,3);
 $fresh=function($id){ WC_Cache_Helper::invalidate_cache_group('orders'); clean_post_cache($id); return wc_get_order($id); };
 $listed=function($id){ return in_array($id,array_map(fn($o)=>$o->get_id(),(new Kunaki_Retry_Queue())->get_failed_orders()),true); };
 $row=function($n){ global $wpdb; return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$n)); };
 $sent=function(){ global $wpdb; $log=maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='mock_kunaki_log'")); return count(array_filter((array)$log,fn($b)=>false!==strpos($b,'<Order>'))); };
 $uncache=function(){ wp_cache_delete('mock_kunaki_log','options'); wp_cache_delete('notoptions','options'); };
 $cron=function() use($uncache){ $uncache(); WC_Cache_Helper::invalidate_cache_group('orders'); do_action('kunaki_wc_retry_failed_orders'); };
 $run_job=function($id) use($uncache){ $uncache(); $q=as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','args'=>['order_id'=>$id],'per_page'=>-1],'ids'); if($q) ActionScheduler::runner()->process_action((int)reset($q),'stage'); return (bool)$q; };
 // An admin puts the order on hold and back to Processing, which queues its submission again.
 $toggle=function($id) use($fresh,$run_job){ $fresh($id)->update_status('on-hold'); $fresh($id)->update_status('processing'); return $run_job($id); };
 $alerted=function($id){ $s="Check Kunaki for order #{$id}"; $m=array_values(array_filter($GLOBALS['mails'],fn($m)=>$s===substr($m['subject'],-strlen($s)))); return 1===count($GLOBALS['mails']) && 1===count($m); };
 $why=function($id) use($fresh,$listed,$row,$sent){ $o=$fresh($id); $m=[]; foreach($o->get_meta_data() as $d) if(0===strpos($d->key,'_kunaki')) $m[$d->key]=is_string($d->value)?substr($d->value,0,70):$d->value;
  return ['sent'=>$sent(),'meta'=>$m,'listed'=>$listed($id),'sending'=>$row("_kunaki_sending_$id"),'failed'=>$row("_kunaki_failed_$id"),'submitted'=>$row("_kunaki_submitted_$id"),'fault'=>$GLOBALS['sl'],'mails'=>array_map(fn($m)=>$m['subject'],$GLOBALS['mails'])]; };
 $is_held=function($id) use($fresh,$listed){ $o=$fresh($id); return $listed($id) && 'exhausted'===Kunaki_Order_Fulfillment::get_failure_state($o); };
 // Whether the fault was hit: a check that passes without it proves nothing.
 $hits=function(){ return !empty($GLOBALS['sl']['hits']); };
 delete_option('mock_kunaki_log');
 $send=function($fault,$reject=false) use($ids,$run_job){ $GLOBALS['mails']=[]; $GLOBALS['sl']=$fault+['on_answer'=>true]; $GLOBALS['sl_reject']=$reject;
  $id=mk($ids['disc'],0,'processing'); $run_job($id); $GLOBALS['sl']['armed']=false; $GLOBALS['sl']['on_answer']=false; $GLOBALS['sl_reject']=false; return $id; };
 // 1. Kunaki turns a new order away, and the write of the message the retry cron looks for is lost.
 $before=$sent(); $a=$send(['key'=>"'_kunaki_fulfillment_error'"],true); $hit=$hits(); $cron(); $run_alerts(); $o=$fresh($a);
 t('save lost: a turned-away order whose failure message is lost is restored and listed, retrying', $hit && $listed($a) && 'retrying'===Kunaki_Order_Fulfillment::get_failure_state($o) && 'Invalid product'===$o->get_meta('_kunaki_fulfillment_error') && !$row("_kunaki_sending_$a") && !$row("_kunaki_failed_$a") && 1===$sent()-$before && !$GLOBALS['mails'], [$hit,$why($a)]);
 // 2. The same, with every failure write and the backup failure record lost: nothing records Kunaki's answer, so the send
 // record stays, and the next retry cron run holds the order with one alert, like a send that died.
 $before=$sent(); $b=$send(['key'=>'_kunaki_fulfillment','backup'=>true],true); $hit=$hits();
 $kept=(bool)$row("_kunaki_sending_$b"); $cron(); $run_alerts();
 t('save lost: a turned-away order whose failure and backup are both lost keeps its send record, then is held with one alert', $hit && $kept && $is_held($b) && $alerted($b) && !$row("_kunaki_sending_$b") && 1===$sent()-$before, [$kept,$why($b)]);
 // 3. Kunaki answers success with no order ID, and the hold's writes are lost: the send record stays, and the next cron run holds it.
 $before=$sent(); update_option('mock_kunaki_mode','no_id'); $c=$send(['key'=>'_kunaki_fulfillment']); $hit=$hits(); update_option('mock_kunaki_mode','ok');
 $kept=(bool)$row("_kunaki_sending_$c"); $cron(); $run_alerts();
 t('save lost: a success with no order ID whose hold is lost keeps its send record, then is held with one alert', $hit && $kept && $is_held($c) && $alerted($c) && !$row("_kunaki_sending_$c") && 1===$sent()-$before, [$kept,$why($c)]);
 // 4. Kunaki accepts the order, and every write of "sent" is lost in that request: the backup sent record keeps Kunaki's ID,
 // and the next send restores the order instead of sending it again.
 $before=$sent(); $d=$send(['key'=>"'_kunaki_submitted'"]); $hit=$hits(); $backup=$row("_kunaki_submitted_$d"); $kept=(bool)$row("_kunaki_sending_$d");
 t('save lost: an accepted order whose "sent" write is always lost keeps its send record, for the next retry cron run', $hit && $kept, [$kept,$why($d)]);
 $toggle($d); $o=$fresh($d);
 t('save lost: an accepted order whose "sent" write is always lost is restored from its backup, not sent again', $hit && $backup && 'yes'===$o->get_meta('_kunaki_submitted') && $backup===$o->get_meta('_kunaki_order_id') && !$row("_kunaki_submitted_$d") && 1===$sent()-$before, [$backup,$why($d)]);
 // 5. The same write lost once: saved again in the same request, so no backup record is needed.
 $before=$sent(); $e=$send(['key'=>"'_kunaki_submitted'",'once'=>true]); $hit=$hits(); $backup=$row("_kunaki_submitted_$e"); $o=$fresh($e); $marked='yes'===$o->get_meta('_kunaki_submitted'); $toggle($e);
 t('save lost: an accepted order whose "sent" write is lost once is marked sent in the same request, and not sent again', $hit && $marked && !$backup && 1===$sent()-$before, [$marked,$backup,$why($e)]);
 // 6. The backup sent record is restored, and that save is lost once: the backup stays, and the next send restores it.
 $before=$sent(); $GLOBALS['mails']=[]; $f=mk($ids['disc'],0,'processing'); global $wpdb;
 $wpdb->insert($wpdb->options,['option_name'=>"_kunaki_submitted_$f",'option_value'=>'KUNBACKUP','autoload'=>'no']);
 $GLOBALS['sl']=['key'=>"'_kunaki_submitted'",'once'=>true,'armed'=>true]; $run_job($f); $hit=$hits(); $GLOBALS['sl']=null;
 $backup=$row("_kunaki_submitted_$f"); $toggle($f); $o=$fresh($f);
 t('save lost: a restore from the backup sent record whose save is lost keeps the backup, and the next send restores it', $hit && 'KUNBACKUP'===$backup && 'yes'===$o->get_meta('_kunaki_submitted') && 'KUNBACKUP'===$o->get_meta('_kunaki_order_id') && !$row("_kunaki_submitted_$f") && 0===$sent()-$before, [$backup,$why($f)]);
 // 7. Kunaki accepts the order, and every write of its ID is lost in that request. Marked sent with no ID, nothing would
 // look at it again: no Kunaki box, no status sync. So it isn't marked sent: the backup sent record keeps Kunaki's ID and
 // the send record stays, and the next retry cron run marks it sent from the backup.
 $before=$sent(); $g=$send(['key'=>"'_kunaki_order_id'"]); $hit=$hits(); $o=$fresh($g);
 $left=['sent'=>$o->get_meta('_kunaki_submitted'),'backup'=>$row("_kunaki_submitted_$g"),'sending'=>(bool)$row("_kunaki_sending_$g")];
 t('save lost: an accepted order whose ID write is always lost is not marked sent, and keeps its ID in its backup and its send record', $hit && ''===$left['sent'] && $left['backup'] && $left['sending'] && 1===$sent()-$before, [$left,$why($g)]);
 $cron(); $o=$fresh($g);
 t('save lost: the next retry cron run marks it sent with that ID, and sends nothing', $left['backup'] && 'yes'===$o->get_meta('_kunaki_submitted') && $left['backup']===$o->get_meta('_kunaki_order_id') && !$row("_kunaki_submitted_$g") && !$row("_kunaki_sending_$g") && 1===$sent()-$before, [$left,$why($g)]);
 // 8. The same, and an admin moves the order to On hold and back before any cron run: marked sent from the backup.
 $before=$sent(); $h=$send(['key'=>"'_kunaki_order_id'"]); $hit=$hits(); $backup=$row("_kunaki_submitted_$h"); $toggle($h); $o=$fresh($h);
 t('save lost: the same order moved to On hold and back before the cron is marked sent from its backup, and not sent again', $hit && $backup && 'yes'===$o->get_meta('_kunaki_submitted') && $backup===$o->get_meta('_kunaki_order_id') && !$row("_kunaki_submitted_$h") && !$row("_kunaki_sending_$h") && 1===$sent()-$before, [$backup,$why($h)]);
 // 9. The ID's write lost once: saved again in the same request, then the order is marked sent.
 $before=$sent(); $i=$send(['key'=>"'_kunaki_order_id'",'once'=>true]); $hit=$hits(); $o=$fresh($i);
 t('save lost: an accepted order whose ID write is lost once is marked sent with its ID in the same request', $hit && 'yes'===$o->get_meta('_kunaki_submitted') && ''!==$o->get_meta('_kunaki_order_id') && !$row("_kunaki_submitted_$i") && !$row("_kunaki_sending_$i") && 1===$sent()-$before, $why($i));
 // 11. (Before 10, which cancels the other orders first.) Every write of the order's own Kunaki meta is lost once Kunaki
 // has answered: none of what a send saves with the ID lands, only the backup sent record and the send record. The next
 // retry cron run marks it sent from the backup, with what the send would have saved: the all-items flag and address hash
 // from the order as it is, the send time from the send record.
 $before=$sent(); $l=$send(['key'=>"'_kunaki_"]); $hit=$hits(); $o=$fresh($l);
 $started11=$row("_kunaki_sending_$l"); $backup11=$row("_kunaki_submitted_$l");
 $s11=['all_items'=>$o->get_meta('_kunaki_all_items'),'hash'=>$o->get_meta('_kunaki_address_hash'),'submitted_at'=>$o->get_meta('_kunaki_submitted_at')];
 t('save lost: an accepted order whose Kunaki meta writes are all lost keeps its ID in its backup, and its send record', $hit && ''===$o->get_meta('_kunaki_submitted') && $backup11 && $started11 && ['all_items'=>'','hash'=>'','submitted_at'=>'']===$s11 && 1===$sent()-$before, [$backup11,$started11,$s11,$why($l)]);
 $cron(); $o=$fresh($l);
 $s11=['all_items'=>$o->get_meta('_kunaki_all_items'),'hash'=>$o->get_meta('_kunaki_address_hash'),'submitted_at'=>$o->get_meta('_kunaki_submitted_at')];
 t('save lost: the next retry cron run marks it sent from the backup, with its all-items flag, address hash and send time', $backup11 && 'yes'===$o->get_meta('_kunaki_submitted') && $backup11===$o->get_meta('_kunaki_order_id') && 'yes'===$s11['all_items'] && Kunaki_Order_Fulfillment::get_address_hash($o)===$s11['hash'] && $started11 && gmdate('c',(int)$started11)===$s11['submitted_at'] && !$row("_kunaki_submitted_$l") && !$row("_kunaki_sending_$l") && 1===$sent()-$before, [$backup11,$started11,$s11,$why($l)]);
 global $wpdb; t('save lost: no send record is left behind', 0===(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_kunaki\\_sending\\_%'"));
 foreach([$a,$b,$c,$d,$e,$f,$g,$h,$i,$l] as $x) $fresh($x)->update_status('cancelled');
 // 10. Kunaki accepts the order, and the delete of its backup sent record is lost once the order is saved as sent. Kunaki
 // later declines it, and the admin resubmits it: a new Kunaki order must be sent, not the order marked sent again from
 // the declined ID left in the record. After the others are cancelled, so status sync only meets this order.
 $GLOBALS['sl_drop']=false;
 add_filter('query',function($q){ return $GLOBALS['sl_drop']&&preg_match('/^\s*DELETE/i',$q)&&false!==strpos($q,'options')&&false!==strpos($q,"'_kunaki_submitted_") ? '' : $q; });
 $before=$sent(); $GLOBALS['sl_drop']=true; $j=$send(['key'=>"'_kunaki_no_such_key'"]); $GLOBALS['sl_drop']=false; $o=$fresh($j); $old=(string)$o->get_meta('_kunaki_order_id');
 t('save lost: a sent order whose backup sent record was not deleted still has it, with its Kunaki ID', 'yes'===$o->get_meta('_kunaki_submitted') && ''!==$old && $old===$row("_kunaki_submitted_$j") && 1===$sent()-$before, $why($j));
 update_option('mock_kunaki_status','DECLINED'); (new Kunaki_Order_Status_Sync())->sync_all_pending_orders(); update_option('mock_kunaki_status','PROCESSING');
 $o=$fresh($j); $declined='on-hold'===$o->get_status() && 'DECLINED'===$o->get_meta('_kunaki_order_status');
 $o->update_status('processing'); $run_job($j); $uncache(); $r=(new Kunaki_Order_Fulfillment())->prepare_for_retry($j); $o=$fresh($j);
 t('save lost: resubmitting it once Kunaki declines it sends a new Kunaki order, under a new ID', $declined && true===$r && 2===$sent()-$before && 'yes'===$o->get_meta('_kunaki_submitted') && ''!==(string)$o->get_meta('_kunaki_order_id') && $old!==(string)$o->get_meta('_kunaki_order_id') && !$row("_kunaki_submitted_$j"), [$declined,$r,$old,$why($j)]);
 $fresh($j)->update_status('cancelled');
 foreach($was as $opt=>$v){ if(false===$v) delete_option($opt); else update_option($opt,$v); }
 if(false!==$gap) update_option('kunaki_wc_catch_up_last_gap',$gap,false);
 break;
case 'double_retry':
 // The retry cron loads its whole batch first. An admin clicks Retry on an order in that batch (process B, a separate `wp`
 // process with its own memory), which sends it and releases the lock before the cron reaches it. The cron's cached copy
 // still says "not submitted", so its re-check after the lock must read past that cache, or the order is sent twice.
 // Run just before update_screen(), which cancels every Processing order anyway: none here may be in the cron's batch.
 // The catch-up scenarios leave a long break on record, which would hold $o1 instead of skipping it (and save it).
 // Put back afterwards: the uninstall checks need it.
 $gap=get_option('kunaki_wc_catch_up_last_gap'); delete_option('kunaki_wc_catch_up_last_gap');
 update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker');
 foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 $o1=mk($ids['disc']); $o2=mk($ids['disc']);
 foreach([$o1=>time()-120,$o2=>time()-60] as $id=>$at){ $o=wc_get_order($id); $o->set_date_created($at); $o->set_status('processing'); $o->save(); }
 foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q);
 // Both failed their first attempt. $o1 failed again a minute ago, so the cron skips it for backoff and saves nothing:
 // any order save would clear the cron's order cache and hide the bug.
 foreach([$o1=>1,$o2=>0] as $id=>$n){ $o=wc_get_order($id); $o->update_meta_data('_kunaki_fulfillment_error','Kunaki was unreachable.'); $o->update_meta_data('_kunaki_fulfillment_attempts',$n); if($n) $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',time()-60)); $o->save(); }
 // B runs when the cron clears an expired lock on $o2: after it has read $o2 for its decisions, just before it takes the lock.
 $b=null;
 add_filter('query',function($q) use($o2,&$b){
  if(null===$b && false!==strpos($q,"'_kunaki_lock_{$o2}'") && 0===stripos(ltrim($q),'DELETE')){
   $b='running';
   $b=trim((string)shell_exec('wp --path=/var/www/html eval '.escapeshellarg('$r=(new Kunaki_Order_Fulfillment())->prepare_for_retry('.$o2.'); echo is_wp_error($r)?"error: ".$r->get_error_message():"retry ok";').' 2>&1'));
  }
  return $q;
 });
 (new Kunaki_Order_Fulfillment())->retry_failed_orders();
 t('double retry: the Retry itself went through', 'retry ok'===$b, $b);
 // A fresh read, not this process's cache.
 WC_Cache_Helper::invalidate_cache_group('orders'); clean_post_cache($o2);
 $sent=[]; foreach(wc_get_order_notes(['order_id'=>$o2]) as $n) if(false!==strpos($n->content,'submitted to Kunaki successfully')) $sent[]=$n->content;
 $kid=(string)wc_get_order($o2)->get_meta('_kunaki_order_id');
 t('double retry: an order Retry sent while the retry cron had it in its batch is sent once', 1===count($sent) && ''!==$kid && false!==strpos($sent[0],$kid), [$kid,$sent]);
 t('double retry: the order ahead of it was skipped for backoff, not held', ''===(string)wc_get_order($o1)->get_meta('_kunaki_fulfillment_exhausted'));
 if(false!==$gap) update_option('kunaki_wc_catch_up_last_gap',$gap,false);
 break;
case 'probe_outage':
 // Kunaki stays down through six retry cron runs, with three orders retrying, nothing else in flight, and the outage
 // already reported. An order is never the circuit breaker's probe: each run sends a rate lookup, and when it fails
 // no order is sent. Nothing about the orders changes (no attempt, no hold, same error, same last attempt, no note),
 // and no email goes out. A Retry then says why it couldn't send. Once Kunaki is back, the next run sends all three,
 // and the recovery email follows once the order sends have shown Kunaki takes orders.
 $saved=probe_setup(true); update_option('mock_kunaki_mode','down');
 update_option('kunaki_wc_circuit_breaker',wp_json_encode(['state'=>'open','failure_count'=>5,'last_failure_at'=>time()-900,'opened_at'=>time()-900,'probe_at'=>0]),false);
 $orders=[]; foreach(['1 St','2 St','3 St'] as $a) $orders[]=probe_order($ids,$a);
 $snap=function() use($orders,&$shifted){ $r=[]; foreach($orders as $id){ $o=probe_fresh($id); $r[]=[(int)$o->get_meta('_kunaki_fulfillment_attempts'),$o->get_meta('_kunaki_fulfillment_exhausted'),$o->get_meta('_kunaki_fulfillment_error'),strtotime($o->get_meta('_kunaki_fulfillment_failed_at'))+$shifted,count(wc_get_order_notes(['order_id'=>$id]))]; } return $r; };
 // The last attempt's time as it would read without probe_tick() moving it back 15 minutes a run.
 $shifted=0; $before=$snap(); for($run=1;$run<=6;$run++){ probe_tick($orders); $shifted+=900; }
 t('probe outage: six runs with Kunaki down send no order, and one rate lookup each', 0===probe_requests('<Order>') && 6===probe_requests('<ShippingOptions>'), [probe_requests('<Order>'),probe_requests('<ShippingOptions>')]);
 t('probe outage: the orders are left as they were: attempts, not held, error, last attempt and notes', $before===$snap(), [$before,$snap()]);
 t('probe outage: no email while Kunaki stays down', []===$GLOBALS['mails'], $GLOBALS['mails']);
 // A held order, and Retry clicked while Kunaki is still down.
 $h=probe_order($ids,'4 St',''); $o=wc_get_order($h); $o->update_meta_data('_kunaki_fulfillment_exhausted','yes'); $o->update_meta_data('_kunaki_fulfillment_last_error','mock outage'); $o->update_meta_data('_kunaki_fulfillment_attempts',3); $o->save();
 $s=json_decode((string)get_option('kunaki_wc_circuit_breaker'),true); $s['opened_at']-=900; update_option('kunaki_wc_circuit_breaker',wp_json_encode($s),false);
 $r=(new Kunaki_Order_Fulfillment())->prepare_for_retry($h); probe_fresh($h)->update_status('cancelled');
 t('probe outage: a Retry while Kunaki is down answers why it sent nothing', is_wp_error($r) && 'Kunaki is still not answering (mock outage), so this order was not sent. It is retried automatically once Kunaki answers.'===$r->get_error_message(), is_wp_error($r)?$r->get_error_message():$r);
 update_option('mock_kunaki_mode','ok'); delete_option('mock_kunaki_log'); probe_tick($orders);
 $done=array_map(fn($id)=>probe_fresh($id)->get_meta('_kunaki_submitted'),$orders);
 t('probe outage: once Kunaki is back, the next run sends all three and closes the circuit', 3===probe_requests('<Order>') && ['yes','yes','yes']===$done && 'closed'===(json_decode((string)get_option('kunaki_wc_circuit_breaker'),true)['state']??''), [probe_requests('<Order>'),$done,get_option('kunaki_wc_circuit_breaker')]);
 probe_tick($orders);
 t('probe outage: one "Kunaki API recovered" email follows, and nothing else', 1===probe_mails('Kunaki API recovered') && 1===count($GLOBALS['mails']), $GLOBALS['mails']);
 probe_restore($saved,$orders);
 break;
case 'probe_bad_order':
 // Kunaki is back after a reported outage, but fails order A with HTTP 500 every time, the way an outage would. A
 // is the oldest order waiting, B a second younger. Sent as the probe, A was free each run and the circuit never
 // closed for B. Now the rate lookup closes it, B is sent, the recovery is reported, and A uses its attempts and is
 // held with its alert. The filter runs after the mock (priority 10), which ignores earlier answers, and logs
 // nothing: the mock has logged the request already.
 $saved=probe_setup(true);
 $bad=function($pre,$args,$url){ return false!==strpos($url,'kunaki.com') && false!==strpos((string)$args['body'],'Poison') ? ['headers'=>[],'body'=>'Server Error','response'=>['code'=>500,'message'=>'Internal Server Error'],'cookies'=>[]] : $pre; };
 add_filter('pre_http_request',$bad,PHP_INT_MAX,3);
 update_option('kunaki_wc_circuit_breaker',wp_json_encode(['state'=>'open','failure_count'=>5,'last_failure_at'=>time()-900,'opened_at'=>time()-900,'probe_at'=>0]),false);
 $a=probe_order($ids,'13 Poison St'); $b=probe_order($ids,'1 Fine St'); $orders=[$a,$b];
 probe_tick($orders);
 t('probe bad order: after one run, B is sent and the circuit is closed', 'yes'===probe_fresh($b)->get_meta('_kunaki_submitted') && 'closed'===(json_decode((string)get_option('kunaki_wc_circuit_breaker'),true)['state']??''), [probe_fresh($b)->get_meta('_kunaki_submitted'),get_option('kunaki_wc_circuit_breaker')]);
 probe_tick($orders);
 t('probe bad order: the recovery is reported once, B being sent showed Kunaki takes orders', 1===probe_mails('Kunaki API recovered'), $GLOBALS['mails']);
 probe_tick($orders); $oa=probe_fresh($a);
 t('probe bad order: A uses its attempts and is held, with one "could not be sent" email', 'yes'===$oa->get_meta('_kunaki_fulfillment_exhausted') && 3===(int)$oa->get_meta('_kunaki_fulfillment_attempts') && 1===probe_mails('could not be sent'), [$oa->get_meta('_kunaki_fulfillment_attempts'),$oa->get_meta('_kunaki_fulfillment_exhausted'),$GLOBALS['mails']]);
 t('probe bad order: B is sent once', 1===probe_requests('<Order>','1 Fine St'), probe_requests('<Order>','1 Fine St'));
 remove_filter('pre_http_request',$bad,PHP_INT_MAX); probe_restore($saved,$orders);
 break;
case 'probe_partial':
 // Kunaki answers rate lookups but HTTP 500 to every order. With fewer orders waiting than the breaker's threshold,
 // the lookup's close stays closed while each order fails. Announced, it sent "Kunaki API recovered" next to the
 // "could not be sent" emails. The lookup closes the circuit quietly, so there is one outage email, one per order
 // held, and no recovery email or check queued at any point.
 $saved=probe_setup(false);
 $partial=function($pre,$args,$url){ return false!==strpos($url,'kunaki.com') && 0===strpos((string)$args['body'],'<Order>') ? ['headers'=>[],'body'=>'Server Error','response'=>['code'=>500,'message'=>'Internal Server Error'],'cookies'=>[]] : $pre; };
 add_filter('pre_http_request',$partial,PHP_INT_MAX,3);
 $orders=[]; foreach(['1 St','2 St','3 St'] as $a) $orders[]=probe_order($ids,$a,'',true);
 run_queue(); probe_alerts();
 $held=function() use($orders){ return count(array_filter($orders,fn($id)=>'yes'===probe_fresh($id)->get_meta('_kunaki_fulfillment_exhausted'))); };
 $queued=false; for($run=1;$run<=8 && 3>$held();$run++){ probe_tick($orders); $queued=$queued||probe_recovery_queued(); }
 t('probe partial: all three orders are held', 3===$held(), $held());
 t('probe partial: one outage email and one "could not be sent" per order', 1===probe_mails('Kunaki API outage detected') && 3===probe_mails('could not be sent'), $GLOBALS['mails']);
 t('probe partial: no "Kunaki API recovered" email, and no recovery check queued at any point', 0===probe_mails('Kunaki API recovered') && !$queued, [$GLOBALS['mails'],$queued]);
 remove_filter('pre_http_request',$partial,PHP_INT_MAX); probe_restore($saved,$orders);
 break;
case 'probe_slow':
 // Kunaki answers, but slowly: a request given less than 15 seconds times out, as a customer's rate lookup (10
 // seconds) would and an order (30) would not. The outage is reported, the circuit is open, two orders are retrying.
 // The probe's lookup goes out in place of an order and is given as long. Given a customer's time, it failed on
 // every run and no order was sent, however long Kunaki went on answering that way.
 $saved=probe_setup(true);
 $slow=function($pre,$args,$url){ return false!==strpos($url,'kunaki.com') && (int)$args['timeout']<15 ? new WP_Error('http_request_failed','cURL error 28: Operation timed out after '.(1000*(int)$args['timeout']).' milliseconds with 0 bytes received') : $pre; };
 add_filter('pre_http_request',$slow,PHP_INT_MAX,3);
 update_option('kunaki_wc_circuit_breaker',wp_json_encode(['state'=>'open','failure_count'=>5,'last_failure_at'=>time()-900,'opened_at'=>time()-900,'probe_at'=>0]),false);
 $orders=[probe_order($ids,'1 St'),probe_order($ids,'2 St')];
 probe_tick($orders);
 $done=array_map(fn($id)=>probe_fresh($id)->get_meta('_kunaki_submitted'),$orders);
 t('probe slow: the first run sends one rate lookup, then both orders, and closes the circuit', 1===probe_requests('<ShippingOptions>') && 2===probe_requests('<Order>') && ['yes','yes']===$done && 'closed'===(json_decode((string)get_option('kunaki_wc_circuit_breaker'),true)['state']??''), [probe_requests('<ShippingOptions>'),probe_requests('<Order>'),$done,get_option('kunaki_wc_circuit_breaker'),probe_fresh($orders[0])->get_meta('_kunaki_fulfillment_error')]);
 probe_tick($orders);
 t('probe slow: one "Kunaki API recovered" email follows, and nothing else', 1===probe_mails('Kunaki API recovered') && 1===count($GLOBALS['mails']), $GLOBALS['mails']);
 // The scenario's own premise: a customer's lookup is still given the shorter time, and this Kunaki is too slow for it.
 // With the circuit closed, whatever happened above, so that the lookup is sent.
 delete_option('kunaki_wc_circuit_breaker');
 $r=(new Kunaki_API_Client())->get_shipping_options('United States','NY','10001',[['product_id'=>'PXSIMPLE01','quantity'=>1]]);
 t('probe slow: a customer\'s rate lookup is still given the shorter time, and times out', is_wp_error($r) && 'http_request_failed'===$r->get_error_code() && false!==strpos($r->get_error_message(),'after 10000 milliseconds'), is_wp_error($r)?$r->get_error_message():$r);
 remove_filter('pre_http_request',$slow,PHP_INT_MAX); probe_restore($saved,$orders);
 break;
case 'probe_relapse':
 // Kunaki answers rate lookups and HTTP 500 to every order, after a reported outage, with five orders retrying. A
 // customer's rate lookup is the probe, as a real request: it closes the circuit and queues the recovery check, due
 // 15 minutes on. Before then the retry cron's five orders trip the circuit again, and a new order's probe lookup
 // closes it quietly. The check must not report a recovery on the strength of that close. It sent "Kunaki API
 // recovered", and the next trip sent a second "Kunaki API outage detected", with no order accepted at any point.
 // Once Kunaki takes orders again, the recovery is reported, once. The customer's lookup is the API client call
 // the shipping method makes.
 global $wpdb;
 $saved=probe_setup(true);
 $partial=function($pre,$args,$url){ return false!==strpos($url,'kunaki.com') && 0===strpos((string)$args['body'],'<Order>') ? ['headers'=>[],'body'=>'Server Error','response'=>['code'=>500,'message'=>'Internal Server Error'],'cookies'=>[]] : $pre; };
 add_filter('pre_http_request',$partial,PHP_INT_MAX,3);
 update_option('kunaki_wc_circuit_breaker',wp_json_encode(['state'=>'open','failure_count'=>5,'last_failure_at'=>time()-900,'opened_at'=>time()-900,'probe_at'=>0]),false);
 $orders=[]; foreach(['1 St','2 St','3 St','4 St','5 St'] as $a) $orders[]=probe_order($ids,$a);
 $cb=function(){ $s=json_decode((string)get_option('kunaki_wc_circuit_breaker'),true); return is_array($s)?$s:['state'=>'closed']; };
 $flagged=function() use($wpdb){ return null!==$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",Kunaki_Alerts::OUTAGE_FLAG)); };
 // T: a customer's cart asks for rates.
 $r=(new Kunaki_API_Client())->get_shipping_options('United States','NY','10001',[['product_id'=>'PXSIMPLE01','quantity'=>1]]);
 t('probe relapse: a customer\'s rate lookup closes the circuit and queues the recovery check', !is_wp_error($r) && 'closed'===$cb()['state'] && probe_recovery_queued(), [is_wp_error($r)?$r->get_error_message():'answered',$cb(),probe_recovery_queued()]);
 // T+1m: the retry cron sends the five orders. Five HTTP 500s trip the circuit.
 probe_shift($orders,60); do_action('kunaki_wc_retry_failed_orders'); probe_alerts();
 t('probe relapse: the retry cron\'s five orders fail and trip the circuit again', 5===probe_requests('<Order>') && 'open'===$cb()['state'], [probe_requests('<Order>'),$cb()]);
 // T+7m: a new order is paid and its queued send runs. Its probe lookup closes the circuit quietly; the order fails.
 probe_shift($orders,360); $g=probe_order($ids,'6 St','',true); $orders[]=$g; run_queue(); probe_alerts(); $s=$cb();
 t('probe relapse: a new order\'s probe lookup closes the circuit quietly, and the order fails', 'closed'===$s['state'] && !empty($s['unconfirmed']) && 'Kunaki API returned HTTP 500'===probe_fresh($g)->get_meta('_kunaki_fulfillment_error'), [$s,probe_fresh($g)->get_meta('_kunaki_fulfillment_error')]);
 // T+15m: the check queued at T is due.
 probe_shift($orders,485); probe_alerts();
 t('probe relapse: the recovery check reports nothing, and the outage stays flagged', 0===probe_mails('Kunaki API recovered') && $flagged(), [$GLOBALS['mails'],$flagged()]);
 // T+31m: the orders are past their backoff. The circuit is closed, so they are sent, fail, and trip it once more.
 probe_shift($orders,960); do_action('kunaki_wc_retry_failed_orders'); probe_alerts();
 t('probe relapse: the next trip is the same outage: no second "Kunaki API outage detected"', 'open'===$cb()['state'] && 0===probe_mails('Kunaki API outage detected') && 0===probe_mails('Kunaki API recovered'), [$cb(),$GLOBALS['mails']]);
 // Kunaki takes orders again. The orders still waiting are sent, which confirms the close and queues its own check.
 remove_filter('pre_http_request',$partial,PHP_INT_MAX);
 probe_tick($orders);
 $sent=count(array_filter($orders,fn($id)=>'yes'===probe_fresh($id)->get_meta('_kunaki_submitted'))); $held=count(array_filter($orders,fn($id)=>'yes'===probe_fresh($id)->get_meta('_kunaki_fulfillment_exhausted')));
 t('probe relapse: once Kunaki takes orders, the two still waiting are sent and a recovery check is queued', 2===$sent && 4===$held && probe_recovery_queued() && 0===probe_mails('Kunaki API recovered'), [$sent,$held,probe_recovery_queued(),$GLOBALS['mails']]);
 probe_tick($orders);
 t('probe relapse: then one "Kunaki API recovered" email, and the outage is no longer flagged', 1===probe_mails('Kunaki API recovered') && 0===probe_mails('Kunaki API outage detected') && !$flagged(), [$GLOBALS['mails'],$flagged()]);
 probe_restore($saved,$orders);
 break;
case 'retry_exhausted_race':
 // The retry cron decides "retries used up" for each order in its batch. An admin clicks Retry on an order that has used
 // them all (process B), which resets its retries and sends it before the cron reaches it. The cron must decide on the
 // order as it is now, not as it was when the batch loaded, or it marks a sent order as needing attention.
 // The catch-up scenarios leave a long break on record, which would hold the order instead. Put back afterwards.
 $gap=get_option('kunaki_wc_catch_up_last_gap'); delete_option('kunaki_wc_catch_up_last_gap');
 update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker'); delete_option('mock_kunaki_log');
 foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 $id=mk($ids['disc'],0,'processing');
 foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q);
 $o=wc_get_order($id); $o->update_meta_data('_kunaki_fulfillment_error','Kunaki was unreachable.'); $o->update_meta_data('_kunaki_fulfillment_attempts',max(1,absint(get_option('kunaki_wc_max_retries',3)))); $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',time()-DAY_IN_SECONDS)); $o->save();
 // B runs when the cron reads the long-break option: once, after its batch has loaded and before it goes through it.
 $b=null;
 add_filter('pre_option_kunaki_wc_catch_up_last_gap',function($pre) use($id,&$b){
  if(null===$b){
   $b='running';
   $b=trim((string)shell_exec('wp --path=/var/www/html eval '.escapeshellarg('$r=(new Kunaki_Order_Fulfillment())->prepare_for_retry('.$id.'); echo is_wp_error($r)?"error: ".$r->get_error_message():"retry ok";').' 2>&1'));
  }
  return $pre;
 });
 (new Kunaki_Order_Fulfillment())->retry_failed_orders();
 t('exhausted race: the Retry itself went through', 'retry ok'===$b, $b);
 // A fresh read, not this process's cache.
 WC_Cache_Helper::invalidate_cache_group('orders'); clean_post_cache($id); $o=wc_get_order($id);
 // B wrote the mock's log, so it is read from the database: this process's option cache predates it.
 global $wpdb; $mlog=maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='mock_kunaki_log'"));
 $sent=count(array_filter(is_array($mlog)?$mlog:[],fn($x)=>false!==strpos($x,'<Order>')));
 t('exhausted race: the order is sent once', 1===$sent && 'yes'===$o->get_meta('_kunaki_submitted'), [$sent,$o->get_meta('_kunaki_order_id')]);
 $exh=array_filter(wc_get_order_notes(['order_id'=>$id]),fn($n)=>false!==strpos($n->content,'retries exhausted'));
 t('exhausted race: the retry cron does not mark the order it saw sent as needing attention', ''===(string)$o->get_meta('_kunaki_fulfillment_exhausted') && !$exh, [$o->get_meta('_kunaki_fulfillment_exhausted'),$o->get_meta('_kunaki_fulfillment_last_error')]);
 if(false!==$gap) update_option('kunaki_wc_catch_up_last_gap',$gap,false);
 break;
case 'retry_in_flight':
 // The plugin is back from a long break, and an order that failed before it is still retrying (it has its failure message,
 // so the retry cron loads it). An admin clicks Retry on it. Retry resets its retries and saves, then takes the lock and
 // waits on Kunaki. The retry cron runs then (process B). The order still failed before the break, so B would hold it,
 // and the hold outlives the Retry's success. B must leave an order alone while someone holds its lock.
 $gap=get_option('kunaki_wc_catch_up_last_gap');
 $on=time()-HOUR_IN_SECONDS; update_option('kunaki_wc_catch_up_last_gap',['off'=>$on-3*DAY_IN_SECONDS,'on'=>$on],false);
 update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker'); delete_option('mock_kunaki_log');
 foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 $id=mk($ids['disc'],0,'processing');
 foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q);
 $o=wc_get_order($id); $o->update_meta_data('_kunaki_fulfillment_error','Kunaki was unreachable.'); $o->update_meta_data('_kunaki_fulfillment_attempts',1); $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',$on-4*DAY_IN_SECONDS)); $o->save();
 // B runs while this process's Retry sends the order: on its request to Kunaki, before the mock answers it.
 $b=null;
 add_filter('pre_http_request',function($pre,$args) use(&$b){
  if(null===$b && 0===strpos((string)$args['body'],'<Order>')){
   $b='running';
   $b=trim((string)shell_exec('wp --path=/var/www/html eval '.escapeshellarg('(new Kunaki_Order_Fulfillment())->retry_failed_orders(); echo "cron ok";').' 2>&1'));
  }
  return $pre;
 },5,2);
 $r=(new Kunaki_Order_Fulfillment())->prepare_for_retry($id);
 t('retry in flight: the retry cron ran while the Retry was sending', 'cron ok'===$b, $b);
 t('retry in flight: the Retry went through', true===$r, is_wp_error($r)?$r->get_error_message():$r);
 // B wrote to the order, so it is read past this process's cache.
 WC_Cache_Helper::invalidate_cache_group('orders'); clean_post_cache($id); $o=wc_get_order($id);
 $held=array_filter(wc_get_order_notes(['order_id'=>$id]),fn($n)=>false!==strpos($n->content,'inactive for a day or more'));
 t('retry in flight: the order is sent and not held as needing attention', 'yes'===$o->get_meta('_kunaki_submitted') && ''===(string)$o->get_meta('_kunaki_fulfillment_exhausted') && !$held, [$o->get_meta('_kunaki_submitted'),$o->get_meta('_kunaki_fulfillment_exhausted'),$o->get_meta('_kunaki_fulfillment_last_error')]);
 if(false!==$gap) update_option('kunaki_wc_catch_up_last_gap',$gap,false); else delete_option('kunaki_wc_catch_up_last_gap');
 break;
case 'cancelled_mid_batch':
 // The retry cron loads its batch. Before it reaches an order, an admin cancels it (process B). The order keeps its failure
 // message, and the cron must not send it.
 $gap=get_option('kunaki_wc_catch_up_last_gap'); delete_option('kunaki_wc_catch_up_last_gap');
 update_option('mock_kunaki_mode','ok'); delete_option('kunaki_wc_circuit_breaker'); delete_option('mock_kunaki_log');
 foreach(wc_get_orders(['status'=>['processing'],'limit'=>-1,'return'=>'ids']) as $x) wc_get_order($x)->update_status('cancelled');
 $id=mk($ids['disc'],0,'processing');
 foreach(as_get_scheduled_actions(['hook'=>'kunaki_wc_submit_order','status'=>'pending','per_page'=>-1],'ids') as $q) ActionScheduler::store()->cancel_action($q);
 $o=wc_get_order($id); $o->update_meta_data('_kunaki_fulfillment_error','Kunaki was unreachable.'); $o->update_meta_data('_kunaki_fulfillment_attempts',1); $o->update_meta_data('_kunaki_fulfillment_failed_at',gmdate('c',time()-DAY_IN_SECONDS)); $o->save();
 // B runs when the cron reads the long-break option: once, after its batch has loaded and before it goes through it.
 $b=null;
 add_filter('pre_option_kunaki_wc_catch_up_last_gap',function($pre) use($id,&$b){
  if(null===$b){
   $b='running';
   $b=trim((string)shell_exec('wp --path=/var/www/html eval '.escapeshellarg('wc_get_order('.$id.')->update_status("cancelled"); echo "cancel ok";').' 2>&1'));
  }
  return $pre;
 });
 (new Kunaki_Order_Fulfillment())->retry_failed_orders();
 // WooCommerce's cancellation email adds the container's harmless sendmail warning to B's output.
 t('cancelled mid-batch: the order was cancelled while the cron had it in its batch', false!==strpos((string)$b,'cancel ok'), $b);
 global $wpdb; $mlog=maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='mock_kunaki_log'"));
 $sent=count(array_filter(is_array($mlog)?$mlog:[],fn($x)=>false!==strpos($x,'<Order>')));
 WC_Cache_Helper::invalidate_cache_group('orders'); clean_post_cache($id); $o=wc_get_order($id);
 t('cancelled mid-batch: the retry cron does not send it', 0===$sent && ''===(string)$o->get_meta('_kunaki_submitted'), [$sent,$o->get_status(),$o->get_meta('_kunaki_order_id')]);
 if(false!==$gap) update_option('kunaki_wc_catch_up_last_gap',$gap,false);
 break;
case 'updates':
 // Update notices from GitHub releases. kunaki-mock.php fakes GitHub: mock_github_release is the latest release it reports
 // (none means GitHub can't be reached), and mock_github_log is every URL it was asked for.
 $file='kunaki-woocommerce/kunaki-woocommerce.php'; $hook='puc_cron_check_updates-kunaki-woocommerce'; $zip='https://github.com/nickmendoza/kunaki-woocommerce/releases/download/v99.0.0/kunaki-woocommerce-v99.0.0.zip';
 add_filter('puc_check_now-kunaki-woocommerce','__return_true'); // Left alone, the library asks GitHub at most every 12 hours.
 $offer=function($release) use($file,$hook){ if(null===$release) delete_option('mock_github_release'); else update_option('mock_github_release',$release,false);
  delete_option('mock_github_log'); do_action($hook); $u=get_site_transient('update_plugins'); return is_object($u)&&isset($u->response[$file])?$u->response[$file]:null; };
 $asked=function($part){ foreach(get_option('mock_github_log',[]) as $url) if(false!==strpos($url,$part)) return true; return false; };
 t('updates: the update checker is running, and its check is scheduled', class_exists('Kunaki_Updater') && false!==wp_next_scheduled($hook) && false!==has_action($hook), [class_exists('Kunaki_Updater'),wp_next_scheduled($hook),has_action($hook)]);
 // The library keeps its checker where a second one for the same slug would be told about it.
 $checker=null; foreach(($GLOBALS['wp_filter']['puc_is_slug_in_use-kunaki-woocommerce']->callbacks[10]??[]) as $cb){ if(is_array($cb['function'])&&is_object($cb['function'][0])) $checker=$cb['function'][0]; }
 t('updates: the checker is built from the library version in the vendor folder, for this plugin', $checker && ltrim(Kunaki_Updater::CHECKER,'\\')===get_class($checker) && ltrim(Kunaki_Updater::API,'\\')===get_class($checker->getVcsApi()) && $file===$checker->pluginFile && 'kunaki-woocommerce'===$checker->slug, $checker?[get_class($checker),$checker->pluginFile,$checker->slug]:null);
 // WordPress runs deactivation callbacks in the order they were registered. Recording the start of the gap has to come first.
 $order=[]; foreach(($GLOBALS['wp_filter']['deactivate_'.$file]->callbacks[10]??[]) as $cb){ $f=$cb['function']; $order[]=$f instanceof Closure?'plugin':(is_array($f)&&is_object($f[0])?get_class($f[0]):'other'); }
 t('updates: at deactivation the plugin\'s own callback runs before the update library\'s', 2===count($order) && 'plugin'===$order[0] && false!==strpos($order[1],'Scheduler'), $order);
 $o=$offer(['tag'=>'v99.0.0','zip'=>true]);
 t('updates: a newer release with the ZIP is offered, with that ZIP as the download', $o && '99.0.0'===$o->new_version && $zip===$o->package, $o);
 t('updates: GitHub was asked for the latest release', $asked('/releases/latest'), get_option('mock_github_log'));
 t('updates: and for the main plugin file as it is at that tag', $asked('/contents/kunaki-woocommerce.php?ref=v99.0.0'), get_option('mock_github_log'));
 $o=$offer(['tag'=>'v'.KUNAKI_WC_VERSION,'zip'=>true]);
 t('updates: the installed version is not offered as an update', null===$o && $asked('/releases/latest'), [$o,get_option('mock_github_log')]);
 // The version in that file's header is what the library goes by, and the tag's only when it can't fetch the file. So the
 // release workflow refuses a tag that isn't the header's version (.github/scripts/check-release-zip.php).
 $o=$offer(['tag'=>'v99.0.0','zip'=>true,'header'=>KUNAKI_WC_VERSION]);
 t('updates: a release tagged without the version bump is not offered, whatever its tag says', null===$o && $asked('/contents/kunaki-woocommerce.php?ref=v99.0.0'), [$o,get_option('mock_github_log')]);
 $o=$offer(['tag'=>'v'.KUNAKI_WC_VERSION,'zip'=>true,'header'=>'99.0.0']);
 t('updates: and a version ahead of its tag is offered under the header\'s number, in the ZIP named after the tag', $o && '99.0.0'===$o->new_version && false!==strpos($o->package,'kunaki-woocommerce-v'.KUNAKI_WC_VERSION.'.zip'), $o);
 $o=$offer(['tag'=>'v99.0.0','zip'=>true,'header'=>false]);
 t('updates: when that file can\'t be fetched, the release is offered under the tag\'s number', $o && '99.0.0'===$o->new_version && $asked('/contents/kunaki-woocommerce.php?ref=v99.0.0'), [$o,get_option('mock_github_log')]);
 // Left to its defaults the library would offer GitHub's "Source code" archive here, then the newest tag, then a branch.
 // None has the vendor folder, so a store that took one would lose the update checker.
 $o=$offer(['tag'=>'v99.0.0','zip'=>false]);
 t('updates: a newer release without the ZIP is not offered', null===$o && $asked('/releases/latest'), [$o,get_option('mock_github_log')]);
 t('updates: and no tag or branch is looked up in its place', !$asked('/tags') && !$asked('/branches') && !$asked('zipball'), get_option('mock_github_log'));
 $o=$offer(null);
 t('updates: nothing is offered while GitHub cannot be reached', null===$o && $asked('/releases/latest'), [$o,get_option('mock_github_log')]);
 delete_option('mock_github_release'); delete_option('mock_github_log');
 break;
case 'screen_paid':
 // The update screen left the plugin inactive: a disc order paid with Kunaki shipping now gets nothing from it.
 t('update screen: the plugin is inactive while this order is paid', !class_exists('Kunaki_Order_Fulfillment'));
 update_option('stage_screen_order',mk($ids['disc'],0,'processing'),false);
 break;
case 'alerts2':
 t('deactivation cancels queued alerts', !as_get_scheduled_actions(['hook'=>'kunaki_wc_send_alert','status'=>'pending','per_page'=>-1],'ids'));
 // Left flagged, the first outage after reactivation would send no alert.
 global $wpdb; $left=$wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='kunaki_wc_alert_outage_open'");
 t('deactivation forgets the flagged outage', null===$left, $left);
 break;
}
