import base64,fcntl,html,html.parser,json,os,re,select,shutil,subprocess,sys,tempfile,urllib.parse,urllib.request,http.cookiejar,time,concurrent.futures as cf
B='http://127.0.0.1:18088'; R=[]
def wp(*a,env=None):
    cmd=['docker','exec','-e','WORDPRESS_DEBUG=1']+sum([['-e',f'{k}={v}'] for k,v in (env or {}).items()],[])+['-i','kunakistaging-cli-1','wp']+list(a)
    p=subprocess.run(cmd,capture_output=True,text=True); open('err-full.txt','a').write(p.stderr); return p.stdout.strip()
def scen(n):
    o=wp('eval-file','/tmp/s.php',env={'SCEN':n}); print(o); 
def t(n,ok,x=''):
    print(('PASS' if ok else 'FAIL')+' '+n+('' if ok else f'  -- {str(x)[:400]}'))
def clear():
    wp('eval','global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE \'%kunaki_ship_%\' OR option_name LIKE \'%kunaki_wc_rates_unavailable%\'"); wp_cache_flush(); delete_option("kunaki_wc_circuit_breaker");')
class Store:
    def __init__(s): s.tok=None
    def req(s,m,p,d=None):
        h={'Content-Type':'application/json'}
        if s.tok: h['Cart-Token']=s.tok
        r=urllib.request.Request(B+'/wp-json/wc/store/v1'+p,method=m,headers=h,data=json.dumps(d).encode() if d else None)
        try: resp=urllib.request.urlopen(r,timeout=60)
        except urllib.error.HTTPError as e: return json.loads(e.read())
        s.tok=resp.headers.get('Cart-Token') or s.tok; return json.loads(resp.read())
def rates(c): return [x for pk in c.get('shipping_rates',[]) for x in pk.get('shipping_rates',[])]
ids=json.loads(wp('option','get','stage_ids','--format=json'))
ADDR={'shipping_address':{'first_name':'A','last_name':'B','address_1':'1 St','city':'NYC','state':'NY','postcode':'10001','country':'US'},'billing_address':{'first_name':'A','last_name':'B','address_1':'1 St','city':'NYC','state':'NY','postcode':'10001','country':'US','email':'c@example.test'}}
def browser():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def browser_address(b):
    # The Store API takes a browser's session cookie with the nonce it hands out.
    n=b.open(B+'/wp-json/wc/store/v1/cart',timeout=60).headers['Nonce']
    return json.loads(b.open(urllib.request.Request(B+'/wp-json/wc/store/v1/cart/update-customer',data=json.dumps(ADDR).encode(),headers={'Content-Type':'application/json','Nonce':n}),timeout=60).read())
def checkout_flow():
    print('--- a new visitor, before and after they give a postal code')
    wp('option','update','mock_kunaki_mode','ok'); clear(); wp('option','delete','mock_kunaki_log')
    v=browser(); v.open(B+f'/?add-to-cart={ids["disc"]}',timeout=60).read(); v.open(B+'/cart/',timeout=60).read()
    c=json.loads(v.open(B+'/wp-json/wc/store/v1/cart',timeout=60).read()); a=c['shipping_address']
    t('new visitor: the disc is in the cart, with the store country and no postal code',c['items_count']==1 and a['country']=='US' and a['postcode']=='',(c['items_count'],a))
    log=json.loads(wp('option','get','mock_kunaki_log','--format=json') or '[]'); t('new visitor: Kunaki is not asked for rates without a postal code',log==[],log)
    c=browser_address(v); t('new visitor: rates appear once there is a postal code',len(rates(c))==1,c.get('shipping_rates'))
    print('--- outage and recovery, Store API + block pages')
    wp('option','update','mock_kunaki_mode','down'); clear()
    s=Store(); s.req('GET','/cart'); s.req('POST','/cart/add-item',{'id':ids['disc'],'quantity':1}); c=s.req('POST','/cart/update-customer',ADDR)
    t('during outage the disc package has no rates',rates(c)==[],rates(c))
    t('outage flag set',wp('transient','get','kunaki_wc_rates_unavailable')!='')
    b=browser(); b.open(B+f'/?add-to-cart={ids["disc"]}',timeout=60).read()
    html=b.open(B+'/checkout/',timeout=60).read().decode(); t('block checkout page shows outage notice','temporarily unavailable' in html,len(html))
    html=b.open(B+'/cart/',timeout=60).read().decode(); t('block cart page shows outage notice','temporarily unavailable' in html)
    n=len(json.loads(wp('option','get','mock_kunaki_log','--format=json') or '[]'))
    s.req('GET','/cart'); n2=len(json.loads(wp('option','get','mock_kunaki_log','--format=json') or '[]')); t('refreshing cart during outage does not call Kunaki again (failure cached)',n==n2,(n,n2))
    wp('option','update','mock_kunaki_mode','ok'); clear()
    c=s.req('GET','/cart'); t('rates return after recovery with NO cart or address change',len(rates(c))==1,c.get('shipping_rates'))
    html=b.open(B+'/checkout/',timeout=60).read().decode(); t('notice gone after recovery','temporarily unavailable' not in html)
    print('--- rates cached before an outage')
    c=browser_address(b); t('the customer has rates before the outage',len(rates(c))==1,c.get('shipping_rates'))
    wp('option','update','mock_kunaki_mode','down'); wp('eval','set_transient("kunaki_wc_rates_unavailable",time(),120);')
    html=b.open(B+'/checkout/',timeout=60).read().decode(); t('customer with working cached rates sees no false notice','temporarily unavailable' not in html)
    wp('option','update','mock_kunaki_mode','ok'); clear()
    print('--- full block-checkout order')
    wp('option','delete','mock_kunaki_log')
    c=s.req('POST','/cart/update-customer',ADDR); pk=c['shipping_rates'][0]; rid=pk['shipping_rates'][0]['rate_id']; s.req('POST','/cart/select-shipping-rate',{'package_id':pk['package_id'],'rate_id':rid})
    r=s.req('POST','/checkout',{**ADDR,'payment_method':'cod'}); oid=r.get('order_id'); t('Store API checkout creates order',bool(oid) and r.get('status') in('processing','on-hold','pending'),r)
    return oid
def variations_cart():
    print('--- mixed variation cart through real shipping packages')
    clear(); s=Store(); s.req('GET','/cart'); s.req('POST','/cart/add-item',{'id':ids['var']['DVD'],'quantity':1}); s.req('POST','/cart/add-item',{'id':ids['var']['CD'],'quantity':2}); wp('option','delete','mock_kunaki_log'); c=s.req('POST','/cart/update-customer',ADDR)
    log=' '.join(json.loads(wp('option','get','mock_kunaki_log','--format=json') or '[]'))
    t('rate request uses each variation ID','PXVARDVD01' in log and 'PXVARCD001' in log,log); t('disc rates offered',len(rates(c))==1,c.get('shipping_rates'))
    s2=Store(); s2.req('GET','/cart'); s2.req('POST','/cart/add-item',{'id':ids['var']['DVD'],'quantity':1}); s2.req('POST','/cart/add-item',{'id':ids['var']['Sticker'],'quantity':1}); c=s2.req('POST','/cart/update-customer',ADDR)
    t('disc variation and non-disc variation split into 2 packages',len(c['shipping_rates'])==2,c['shipping_rates'])
def country_flow():
    print('--- country Kunaki does not ship to, Store API')
    clear(); wp('option','update','mock_kunaki_mode','ok')
    BR={k:{**v,'country':'BR','state':'SP','postcode':'01000-000','city':'Sao Paulo'} for k,v in ADDR.items()}
    codes=lambda c:[e.get('code') for e in c.get('errors',[])]
    s=Store(); s.req('GET','/cart'); s.req('POST','/cart/add-item',{'id':ids['disc'],'quantity':1}); wp('option','delete','mock_kunaki_log')
    c=s.req('POST','/cart/update-customer',BR)
    t('disc cart to Brazil reports a cart error',('kunaki_country_not_supported' in codes(c)),c.get('errors'))
    msg=' '.join(e.get('message','') for e in c.get('errors',[])); t('cart error names the country','be shipped to Brazil' in msg,msg)
    t('no Kunaki call for an unsupported country',json.loads(wp('option','get','mock_kunaki_log','--format=json') or '[]')==[])
    t('no disc rates for Brazil',rates(c)==[],rates(c))
    r=s.req('POST','/checkout',{**BR,'payment_method':'cod'}); t('checkout to Brazil is refused',not r.get('order_id'),r)
    c=s.req('POST','/cart/update-customer',ADDR)
    t('cart error clears when the address changes to a supported country','kunaki_country_not_supported' not in codes(c),c.get('errors')); t('rates return for US',len(rates(c))==1,c.get('shipping_rates'))
    s2=Store(); s2.req('GET','/cart'); s2.req('POST','/cart/add-item',{'id':ids['var']['Sticker'],'quantity':1}); c=s2.req('POST','/cart/update-customer',BR)
    t('non-disc cart to Brazil has no Kunaki error','kunaki_country_not_supported' not in codes(c),c.get('errors'))
    wp('option','update','mock_kunaki_mode','down'); clear(); wp('eval','set_transient("kunaki_wc_rates_unavailable",time(),120);')
    s3=Store(); s3.req('GET','/cart'); s3.req('POST','/cart/add-item',{'id':ids['disc'],'quantity':1}); c=s3.req('POST','/cart/update-customer',BR)
    msg=' '.join(e.get('message','') for e in c.get('errors',[])); t('during an outage, Brazil still gets the country message','Brazil' in msg and 'temporarily' not in msg,msg)
    wp('option','update','mock_kunaki_mode','ok'); clear()
def admin():
    print('--- admin: password field and variation field')
    b=browser(); d=urllib.parse.urlencode({'log':'admin','pwd':'stagepass','wp-submit':'Log In','testcookie':'1'}).encode()
    urllib.request.install_opener(b); b.open(B+'/wp-login.php').read(); b.open(urllib.request.Request(B+'/wp-login.php',data=d),timeout=60).read()
    U=B+'/wp-admin/admin.php?page=wc-settings&tab=kunaki'; h=b.open(U,timeout=60).read().decode()
    t('settings page loaded','kunaki_wc_password' in h,h[:200]); t('saved password absent from page HTML','S3cret-Stage-Pw!' not in h)
    # The last storage mode's catch-up checks held 5 orders. Opening the Failures page answers the notice.
    # Checked on the WordPress dashboard, a page WooCommerce doesn't rearrange notices on.
    N='were not sent to Kunaki automatically'; D=B+'/wp-admin/index.php'; hi=b.open(D,timeout=60).read().decode()
    t('catch-up notice is shown in wp-admin','id="wpbody"' in hi and N in hi and '5 disc orders' in hi,re.findall(r'[^<>]*disc order[^<>]*',hi)[:2] or hi[:200])
    fp=b.open(B+'/wp-admin/admin.php?page=kunaki-failed-orders',timeout=60).read().decode(); t('Failures page loads','Kunaki Failed Orders' in fp,fp[:200])
    hi=b.open(D,timeout=60).read().decode(); t('catch-up notice is gone once the Failures page has been opened','id="wpbody"' in hi and N not in hi,hi[:200])
    m=re.search(r'<input[^>]*name="kunaki_wc_password"[^>]*>',h,re.S); t('password input value empty',m and 'value=""' in m.group(0),m and m.group(0))
    t('autocomplete disabled',m and 'autocomplete="new-password"' in m.group(0)); t('remove-data checkbox present','kunaki_wc_delete_data_on_uninstall' in h)
    non=re.search(r'name="_wpnonce" value="([^"]+)"',h).group(1)
    F={'_wpnonce':non,'save':'Save changes','kunaki_wc_user_id':'pub@example.test','kunaki_wc_mode':'TEST','kunaki_wc_sync_interval':'15','kunaki_wc_max_retries':'3','kunaki_wc_circuit_threshold':'5','kunaki_wc_circuit_cooldown':'5','_wp_http_referer':'/wp-admin/admin.php?page=wc-settings&tab=kunaki'}
    b.open(urllib.request.Request(U,data=urllib.parse.urlencode({**F,'kunaki_wc_password':''}).encode()),timeout=60).read()
    t('saving blank keeps password',wp('eval','echo kunaki_wc_get_password();')=='S3cret-Stage-Pw!',wp('eval','echo kunaki_wc_get_password();'))
    h=b.open(U,timeout=60).read().decode(); non=re.search(r'name="_wpnonce" value="([^"]+)"',h).group(1); F['_wpnonce']=non
    b.open(urllib.request.Request(U,data=urllib.parse.urlencode({**F,'kunaki_wc_password':'New<Pw>%41 x'}).encode()),timeout=60).read()
    t('new password saved intact (special chars)',wp('eval','echo kunaki_wc_get_password();')=='New<Pw>%41 x',wp('eval','echo kunaki_wc_get_password();'))
    wp('option','update','kunaki_wc_password','S3cret-Stage-Pw!')
    E=B+f'/wp-admin/post.php?post={ids["album"]}&action=edit'; h=b.open(E,timeout=60).read().decode()
    ln=re.search(r'load_variations_nonce["\']?:\s*["\']([^"\']+)',h); sn=re.search(r'save_variations_nonce["\']?:\s*["\']([^"\']+)',h)
    t('product edit page has variation nonces',bool(ln and sn))
    aj=B+'/wp-admin/admin-ajax.php'; x=b.open(urllib.request.Request(aj,data=urllib.parse.urlencode({'action':'woocommerce_load_variations','security':ln.group(1),'product_id':ids['album'],'attributes':'','page':1,'per_page':10}).encode()),timeout=60).read().decode()
    t('variation editor renders Kunaki field','kunaki_variation_product_id[0]' in x and 'PXVARCD001' in x,x[:300])
    vid=ids['var']['Sticker']; d={'action':'woocommerce_save_variations','security':sn.group(1),'product_id':ids['album'],'product-type':'variable','variable_post_id[0]':vid,'variation_menu_order[0]':'0','attribute_format[0]':'Sticker','variable_regular_price[0]':'12','variable_stock_status[0]':'instock','kunaki_variation_product_id[0]':'PXSTICKER1'}
    b.open(urllib.request.Request(aj,data=urllib.parse.urlencode(d).encode()),timeout=60).read()
    t('saving variation form stores its Kunaki ID',wp('post','meta','get',str(vid),'_kunaki_product_id')=='PXSTICKER1',wp('post','meta','get',str(vid),'_kunaki_product_id'))
    d['kunaki_variation_product_id[0]']='bad'; b.open(urllib.request.Request(aj,data=urllib.parse.urlencode(d).encode()),timeout=60).read()
    t('invalid ID rejected, previous kept',wp('post','meta','get',str(vid),'_kunaki_product_id')=='PXSTICKER1')
    d['kunaki_variation_product_id[0]']=''; b.open(urllib.request.Request(aj,data=urllib.parse.urlencode(d).encode()),timeout=60).read()
    t('blank removes ID',wp('post','meta','get',str(vid),'_kunaki_product_id')=='')
    print('--- admin: Slack webhook warnings')
    hook=lambda: wp('option','get','kunaki_wc_alert_slack_webhook')
    def save(extra):
        h=b.open(U,timeout=60).read().decode(); F['_wpnonce']=re.search(r'name="_wpnonce" value="([^"]+)"',h).group(1)
        return b.open(urllib.request.Request(U,data=urllib.parse.urlencode({**F,'kunaki_wc_password':'',**extra}).encode()),timeout=60).read().decode()
    ON={'kunaki_wc_alerts_enabled':'1','kunaki_wc_alert_slack_enabled':'1'}; REFUSED='The Slack webhook URL was not saved'; MISSING='there is no webhook URL'
    h=save({**ON,'kunaki_wc_alert_slack_webhook':'https://evil.example/hook'})
    t('refused Slack URL is reported on the settings page',REFUSED in h and MISSING not in h and hook()=='',hook())
    h=save({**ON,'kunaki_wc_alert_slack_webhook':''}); t('Slack alerts on with no URL is reported',MISSING in h and REFUSED not in h)
    h=save({**ON,'kunaki_wc_alert_slack_webhook':'https://hooks.slack.com/services/T0/B0/X0'})
    t('valid Slack URL saves with no warning',REFUSED not in h and MISSING not in h and hook()=='https://hooks.slack.com/services/T0/B0/X0',hook())
    h=save({'kunaki_wc_alert_slack_enabled':'1','kunaki_wc_alert_slack_webhook':''}); t('no Slack warning while alerts are off',REFUSED not in h and MISSING not in h and hook()=='',hook())
def rest_api():
    # WooCommerce lists every settings page in its REST API, with each option's saved value. Asked for here the way a
    # connected service would: over HTTP, with a read-only API key that belongs to a Shop Manager.
    print('--- REST API: the saved Kunaki password and Slack webhook URL are not offered')
    PW='S3cret-Stage-Pw!'; t('the password is saved before the REST checks',wp('eval','echo kunaki_wc_get_password();')==PW)
    # Looked for by its last part: in a JSON answer the slashes of the URL are escaped.
    TOKEN='e2eSecretToken'; HOOK='https://hooks.slack.com/services/T0E2E/B0E2E/'+TOKEN; wp('option','update','kunaki_wc_alert_slack_webhook',HOOK); t('a Slack webhook URL is saved before the REST checks',wp('option','get','kunaki_wc_alert_slack_webhook')==HOOK)
    key=wp('eval','global $wpdb; $u=username_exists("e2emanager"); if(!$u) $u=wp_insert_user(["user_login"=>"e2emanager","user_pass"=>wp_generate_password(),"user_email"=>"manager@example.test","role"=>"shop_manager"]); $ck="ck_".wc_rand_hash(); $cs="cs_".wc_rand_hash(); $wpdb->insert($wpdb->prefix."woocommerce_api_keys",["user_id"=>$u,"description"=>"e2e read-only","permissions"=>"read","consumer_key"=>wc_api_hash($ck),"consumer_secret"=>$cs,"truncated_key"=>substr($ck,-7)]); echo "$ck:$cs";')
    o=urllib.request.build_opener() # No cookies: the logged-in admin must not be who answers.
    def get(p,auth=True,k=None):
        # WooCommerce only takes an API key this way over HTTPS, and the image's wp-config.php goes by this header.
        h={'X-Forwarded-Proto':'https'}
        if auth: h['Authorization']='Basic '+base64.b64encode((k or key).encode()).decode()
        try: r=o.open(urllib.request.Request(B+'/wp-json'+p,headers=h),timeout=60); return r.status,r.read().decode()
        except urllib.error.HTTPError as e: return e.code,e.read().decode()
    # So that a 404 below can only mean "not offered", not "key not accepted".
    c,body=get('/wc/v3/settings/general'); t('the read-only key is accepted: WooCommerce\'s own settings are listed',c==200 and 'woocommerce_default_country' in body,(c,body[:200]))
    for v in ('v3','v2'):
        c,body=get(f'/wc/{v}/settings/kunaki'); L=json.loads(body) if c==200 else []; got=[x.get('id') for x in L] if isinstance(L,list) else []
        t(f'{v}: the Kunaki settings are listed, without the password',c==200 and 'kunaki_wc_user_id' in got and 'kunaki_wc_password' not in got,(c,got or body[:200]))
        t(f'{v}: the saved password is not in that list',PW not in body)
        t(f'{v}: nor is the Slack webhook URL, by name or by value','kunaki_wc_alert_slack_webhook' not in got and 'kunaki_wc_alert_slack_enabled' in got and TOKEN not in body,got)
        c,body=get(f'/wc/{v}/settings/kunaki/kunaki_wc_password'); t(f'{v}: asking for the password setting by name finds nothing',c==404 and PW not in body,(c,body[:200]))
        c,body=get(f'/wc/{v}/settings/kunaki/kunaki_wc_alert_slack_webhook'); t(f'{v}: asking for the Slack webhook URL by name finds nothing',c==404 and TOKEN not in body,(c,body[:200]))
    # Every route that lists a settings page, in whichever API versions this WooCommerce has.
    idx=json.loads(o.open(B+'/wp-json/',timeout=60).read()); pats=sorted(r for r in idx.get('routes',{}) if re.search(r'/settings/\(\?P<group',r) and not r.endswith('/batch'))
    t('the routes that list a settings page were found (v2 and v3 at least)',sum(r.startswith(('/wc/v2/','/wc/v3/')) for r in pats)>=4,pats)
    leaks=[]
    for r in pats:
        for sid in ('kunaki_wc_password','kunaki_wc_alert_slack_webhook'):
            p=re.sub(r'\(\?P<group\w*>[^)]*\)','kunaki',r,count=1); p=re.sub(r'\(\?P<\w+>[^)]*\)',sid,p); body=get(p)[1]
            if PW in body or TOKEN in body: leaks.append(p)
    t('neither the saved password nor the Slack webhook URL is in any answer from them',not leaks,leaks)
    c,body=get('/wc/v3/settings/kunaki',auth=False); t('without a key the settings are refused',c==401 and PW not in body,(c,body[:120]))
    # Off the list, the password can't be set there either. A key that may write changes another setting, and gets "not found" for this one.
    rw=wp('eval','global $wpdb; $ck="ck_".wc_rand_hash(); $cs="cs_".wc_rand_hash(); $wpdb->insert($wpdb->prefix."woocommerce_api_keys",["user_id"=>1,"description"=>"e2e read-write","permissions"=>"read_write","consumer_key"=>wc_api_hash($ck),"consumer_secret"=>$cs,"truncated_key"=>substr($ck,-7)]); echo "$ck:$cs";')
    def put(p,d):
        h={'X-Forwarded-Proto':'https','Content-Type':'application/json','Authorization':'Basic '+base64.b64encode(rw.encode()).decode()}
        try: r=o.open(urllib.request.Request(B+'/wp-json'+p,method='PUT',data=json.dumps(d).encode(),headers=h),timeout=60); return r.status,r.read().decode()
        except urllib.error.HTTPError as e: return e.code,e.read().decode()
    c,body=put('/wc/v3/settings/kunaki/kunaki_wc_max_retries',{'value':'3'}); t('a key that may write can change another Kunaki setting',c==200,(c,body[:200]))
    c,body=put('/wc/v3/settings/kunaki/kunaki_wc_password',{'value':'Changed-Over-REST'}); t('but the password is not found there to change',c==404,(c,body[:200]))
    t('and the saved password is as it was',wp('eval','echo kunaki_wc_get_password();')==PW,wp('eval','echo kunaki_wc_get_password();'))
    c,body=put('/wc/v3/settings/kunaki/kunaki_wc_alert_slack_webhook',{'value':'https://hooks.slack.com/services/T1/B1/changedOverRest'}); t('nor is the Slack webhook URL, which is as it was',c==404 and wp('option','get','kunaki_wc_alert_slack_webhook')==HOOK,(c,body[:200]))
    # WooCommerce's route for reading options by name. Before WooCommerce 11.1.1 it answers an administrator's key with any
    # option; from then on it refuses one that isn't on its own list. Either way the password must not be in the answer:
    # a plain read of the option gives the stored, encrypted value.
    ro=wp('eval','global $wpdb; $ck="ck_".wc_rand_hash(); $cs="cs_".wc_rand_hash(); $wpdb->insert($wpdb->prefix."woocommerce_api_keys",["user_id"=>1,"description"=>"e2e admin read-only","permissions"=>"read","consumer_key"=>wc_api_hash($ck),"consumer_secret"=>$cs,"truncated_key"=>substr($ck,-7)]); echo "$ck:$cs";')
    c,body=get('/wc-admin/options?options=kunaki_wc_password',k=ro); t('an administrator\'s read-only key is not given the password by /wc-admin/options',c in (200,403) and PW not in body,(c,body[:200]))
    wp('eval','update_option("kunaki_wc_alert_slack_webhook","");'); t('the Slack webhook URL is blank again after the REST checks',wp('option','get','kunaki_wc_alert_slack_webhook')=='')
def record_screen():
    # The order's own edit screen, in the storage mode the checks are in: the classic one or the HPOS one.
    print('--- record a Kunaki order ID on the order screen')
    scen('record_held'); st=json.loads(wp('option','get','stage_record_order','--format=json') or 'null'); oid=st['id']; U=st['url']; aj=B+'/wp-admin/admin-ajax.php'
    kid=('8' if 'wc-orders' in U else '7')+'99001'
    state=lambda: wp('eval',f'$o=wc_get_order({oid}); echo $o->get_meta("_kunaki_submitted")."|".$o->get_meta("_kunaki_order_id")."|".$o->get_meta("_kunaki_fulfillment_exhausted");')
    def login(u,p):
        b=browser(); b.open(B+'/wp-login.php').read(); b.open(urllib.request.Request(B+'/wp-login.php',data=urllib.parse.urlencode({'log':u,'pwd':p,'wp-submit':'Log In','testcookie':'1'}).encode()),timeout=60).read(); return b
    def post(b,d):
        try: return b.open(urllib.request.Request(aj,data=urllib.parse.urlencode(d).encode()),timeout=60).read().decode()
        except urllib.error.HTTPError as e: return f'HTTP {e.code} '+e.read().decode()[:120]
    b=login('admin','stagepass'); h=b.open(U,timeout=60).read().decode()
    f=re.search(r'<input[^>]*class="kunaki-record-id"[^>]*>',h)
    t('record_id: the order screen has the Kunaki order ID field and its button',bool(f) and 'class="button kunaki-record-button"' in h and 'Does Kunaki already have this order?' in h,U)
    t('record_id: the field has no name, so it is never posted with the order form',bool(f) and 'name=' not in f.group(0),f and f.group(0))
    m=re.search(r'"recordNonce":"([^"]+)"',h); non=m.group(1) if m else ''
    t('record_id: the screen carries a nonce for the action',bool(non),h[:200])
    d={'action':'kunaki_record_order_id','order_id':oid,'kunaki_order_id':kid,'nonce':non}
    r=post(browser(),d); t('record_id: a request from nobody logged in is refused, and changes nothing','"success":true' not in r and state()=='||yes',(r,state()))
    wp('eval','if(!username_exists("stagesub")) wp_insert_user(["user_login"=>"stagesub","user_pass"=>"subpass","user_email"=>"sub@example.test","role"=>"subscriber"]);')
    r=post(login('stagesub','subpass'),d); t("record_id: a subscriber's request is refused, and changes nothing",'"success":true' not in r and state()=='||yes',(r,state()))
    r=post(b,{**d,'nonce':'0000000000'}); t('record_id: a wrong nonce is refused, and changes nothing','"success":true' not in r and state()=='||yes',(r,state()))
    r=post(b,{**d,'kunaki_order_id':'12<b>'}); t('record_id: markup after a number is refused, not cleaned up and recorded','"success":false' in r and 'letters, digits and hyphens' in r and state()=='||yes',(r,state()))
    r=post(b,{**d,'kunaki_order_id':f' {kid} '}); t('record_id: the ID is recorded from the order screen','"success":true' in r and 'checked automatically' in r and state()==f'yes|{kid}|',(r,state()))
    h=b.open(U,timeout=60).read().decode(); t('record_id: the reloaded order shows the Kunaki order ID, and the field and Retry are gone',f'</strong> {kid}</p>' in h and 'kunaki-record-id' not in h and 'kunaki-retry-button' not in h,re.findall(r'<div class="kunaki-order-info">.*?</div>',h,re.S)[:1])
class Form(html.parser.HTMLParser):
    # The fields of the form with the given id, as a browser submits them.
    def __init__(s,form_id):
        super().__init__(); s.fid=form_id; s.inside=False; s.fields=[]; s.action=''; s.sel=None; s.ta=None; s.first=None
    def handle_starttag(s,tag,a):
        a=dict(a)
        if tag=='form' and a.get('id')==s.fid: s.inside=True; s.action=a.get('action','')
        if not s.inside: return
        if tag=='input' and a.get('name') and a.get('type','text') not in ('submit','button','image','file'):
            if a.get('type') in ('checkbox','radio') and 'checked' not in a: return
            s.fields.append((a['name'],a.get('value','')))
        elif tag=='select' and a.get('name'): s.sel=[a['name'],None]; s.first=None
        elif tag=='option' and s.sel is not None:
            if s.first is None: s.first=a.get('value','')
            if 'selected' in a: s.sel[1]=a.get('value','')
        elif tag=='textarea' and a.get('name'): s.ta=[a['name'],'']
    def handle_endtag(s,tag):
        if tag=='form' and s.inside: s.inside=False
        if tag=='select' and s.sel is not None: s.fields.append((s.sel[0],s.sel[1] if s.sel[1] is not None else (s.first or ''))); s.sel=None
        if tag=='textarea' and s.ta is not None: s.fields.append(tuple(s.ta)); s.ta=None
    def handle_data(s,d):
        if s.ta is not None: s.ta[1]+=d
def held_screen():
    # Held orders moved On hold and back to Processing the way a store owner does it: one with the orders list's bulk
    # actions, one on its own edit screen. Neither is sent, and each order's screen says why, next to Retry and the
    # Kunaki order ID field.
    print('--- a held order moved back to Processing on the admin screens')
    scen('held_screen_orders'); st=json.loads(wp('option','get','stage_held_orders','--format=json') or 'null')
    a=st['no_id']['id']; w=st['waited']['id']; hpos='wc-orders' in st['no_id']['url']
    sent=lambda: int(wp('eval','global $wpdb; $l=maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name=\'mock_kunaki_log\'")); echo count(array_filter((array)$l,fn($b)=>false!==strpos($b,"<Order>")));') or 0)
    state=lambda i: wp('eval',f'WC_Cache_Helper::invalidate_cache_group("orders"); clean_post_cache({i}); $o=wc_get_order({i}); echo $o->get_status()."|".$o->get_meta("_kunaki_submitted")."|".$o->get_meta("_kunaki_fulfillment_exhausted")."|".count(array_filter(wc_get_order_notes(["order_id"=>{i},"type"=>"internal"]),fn($n)=>false!==strpos($n->content,"This order was not sent to Kunaki: it is held, waiting for you.")));')
    run=lambda: wp('eval','wp_cache_delete("mock_kunaki_log","options"); wp_cache_delete("notoptions","options"); foreach(as_get_scheduled_actions(["hook"=>"kunaki_wc_submit_order","status"=>"pending","per_page"=>-1],"ids") as $i) ActionScheduler::runner()->process_action($i,"s");')
    b=browser(); b.open(B+'/wp-login.php').read(); b.open(urllib.request.Request(B+'/wp-login.php',data=urllib.parse.urlencode({'log':'admin','pwd':'stagepass','wp-submit':'Log In','testcookie':'1'}).encode()),timeout=60).read()
    get=lambda u: b.open(u if u.startswith('http') else B+u,timeout=60).read().decode()
    def bulk(status,i):
        # Without _wp_http_referer, WooCommerce's bulk action redirects in a loop.
        lst,key,base=('/wp-admin/admin.php?page=wc-orders','id[]',[('page','wc-orders')]) if hpos else ('/wp-admin/edit.php?post_type=shop_order','post[]',[('post_type','shop_order')])
        m=re.search(r'name="_wpnonce" value="([^"]+)"',get(lst))
        q=base+[('action','mark_'+status),('_wpnonce',m.group(1) if m else ''),('_wp_http_referer',lst),(key,i)]
        get(lst.split('?')[0]+'?'+urllib.parse.urlencode(q))
    def edit(status,i):
        u=f'/wp-admin/admin.php?page=wc-orders&action=edit&id={i}' if hpos else f'/wp-admin/post.php?post={i}&action=edit'
        f=Form('order' if hpos else 'post'); f.feed(get(u))
        fields=[(k,'wc-'+status if k=='order_status' else v) for k,v in f.fields]+([] if hpos else [('save','Update')])
        act=html.unescape(f.action) if f.action else u; act=act if act.startswith('http') else B+(act if act.startswith('/') else '/wp-admin/'+act)
        b.open(urllib.request.Request(act,data=urllib.parse.urlencode(fields).encode()),timeout=60).read()
        return any(k=='order_status' for k,_ in f.fields)
    before=sent(); t('held_screen: both orders start held',state(a)=='processing||yes|0' and state(w)=='processing||yes|0',(state(a),state(w)))
    bulk('on-hold',a); t('held_screen: the bulk action puts the held order On hold',state(a).startswith('on-hold|'),state(a))
    bulk('processing',a); run()
    t('held_screen: moved back to Processing with the bulk action, the held order is not sent, stays held, and gets one note',sent()==before and state(a)=='processing||yes|1',(before,sent(),state(a)))
    found=edit('on-hold',w); t('held_screen: the edit form puts the other held order On hold',found and state(w).startswith('on-hold|'),(found,state(w)))
    edit('processing',w); run()
    t('held_screen: moved back to Processing on its edit screen, it is not sent either, stays held, and gets one note',sent()==before and state(w)=='processing||yes|1',(before,sent(),state(w)))
    for i,k in ((a,'no_id'),(w,'waited')):
        h=get(st[k]['url'])
        t(f'held_screen: {k}: the order screen shows the note, with Retry and the Kunaki order ID field',
          'This order was not sent to Kunaki: it is held, waiting for you.' in h and 'kunaki-retry-button' in h and 'class="kunaki-record-id"' in h,re.findall(r'<div class="kunaki-order-info">.*?</div>',h,re.S)[:1])
    wp('eval',f'foreach([{a},{w}] as $i) wc_get_order($i)->update_status("cancelled");')
def chrome_bin():
    # Chrome or Chromium, for the checks that run a page's own script. CHROME_BIN names one that isn't found here.
    for c in [os.environ.get('CHROME_BIN'),'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome','google-chrome','google-chrome-stable','chromium','chromium-browser']:
        if c and (os.path.exists(c) or shutil.which(c)): return c
    raise RuntimeError('Chrome or Chromium was not found. Install one, or name it in CHROME_BIN.')
class Chrome:
    # Headless Chrome, driven over its DevTools pipe: JSON messages, each ended by a NUL byte, which Chrome reads on file
    # descriptor 3 and answers on 4. Nothing but the standard library is needed. A read that takes over a minute is an error.
    def __init__(s):
        exe=chrome_bin(); s.dir=tempfile.mkdtemp(); a,s.w=os.pipe(); s.r,b=os.pipe(); hi=fcntl.fcntl(a,fcntl.F_DUPFD,20); ho=fcntl.fcntl(b,fcntl.F_DUPFD,20)
        s.p=subprocess.Popen([exe,'--headless=new','--no-sandbox','--disable-gpu','--no-first-run','--user-data-dir='+s.dir,'--remote-debugging-pipe','about:blank'],preexec_fn=lambda:(os.dup2(hi,3),os.dup2(ho,4)),close_fds=False,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        for f in (a,b,hi,ho): os.close(f)
        s.n=0; s.buf=b''; s.sid=None
        s.sid=s.cmd('Target.attachToTarget',{'targetId':s.cmd('Target.createTarget',{'url':'about:blank'})['targetId'],'flatten':True})['sessionId']; s.cmd('Page.enable')
    def read(s):
        end=time.time()+60
        while b'\0' not in s.buf:
            if not select.select([s.r],[],[],max(0,end-time.time()))[0]: raise RuntimeError('Chrome did not answer within a minute.')
            d=os.read(s.r,65536)
            if not d: raise RuntimeError('Chrome closed its DevTools pipe.')
            s.buf+=d
        m,s.buf=s.buf.split(b'\0',1); return json.loads(m)
    def cmd(s,method,params=None,until=None):
        # Sends one command and hands back its result, once the event named in `until` (if any) has been seen as well.
        s.n+=1; m={'id':s.n,'method':method,'params':params or {}}
        if s.sid: m['sessionId']=s.sid
        os.write(s.w,json.dumps(m).encode()+b'\0'); res=None; seen=until is None
        while res is None or not seen:
            x=s.read()
            if x.get('id')==s.n:
                if 'error' in x: raise RuntimeError(method+': '+json.dumps(x['error']))
                res=x.get('result',{})
            elif x.get('method')==until: seen=True
        return res
    def js(s,expr):
        r=s.cmd('Runtime.evaluate',{'expression':expr,'returnByValue':True})
        if 'exceptionDetails' in r: raise RuntimeError(json.dumps(r['exceptionDetails'])[:300])
        return r['result'].get('value')
    def open(s,url): s.cmd('Page.navigate',{'url':url},until='Page.loadEventFired')
    def enter(s):
        # A real key press, with the browser's own default action: in a form's text field, that posts the form.
        k={'key':'Enter','code':'Enter','windowsVirtualKeyCode':13,'nativeVirtualKeyCode':13}
        s.cmd('Input.dispatchKeyEvent',{**k,'type':'keyDown','text':'\r'}); s.cmd('Input.dispatchKeyEvent',{**k,'type':'keyUp'})
    def close(s):
        try:
            if s.p.poll() is None: s.cmd('Browser.close')
        except Exception: pass
        try: s.p.wait(timeout=10)
        except Exception: s.p.kill(); s.p.wait()
        os.close(s.r); os.close(s.w); shutil.rmtree(s.dir,ignore_errors=True)
def record_script():
    # The order screen's own script, run in a browser: a click on Record ID, and the Enter key in its field. `here` is a mark
    # left on the page before each: it is gone if the page was loaded again, which is what posting the order form does.
    print('--- the Kunaki order ID field in a browser')
    scen('record_held'); st=json.loads(wp('option','get','stage_record_order','--format=json') or 'null'); oid=st['id']; U=st['url']; kid=('8' if 'wc-orders' in U else '7')+'99002'
    state=lambda: wp('eval',f'$o=wc_get_order({oid}); echo $o->get_meta("_kunaki_submitted")."|".$o->get_meta("_kunaki_order_id")."|".$o->get_meta("_kunaki_fulfillment_exhausted");')
    jar=http.cookiejar.CookieJar(); b=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar)); b.open(B+'/wp-login.php').read(); b.open(urllib.request.Request(B+'/wp-login.php',data=urllib.parse.urlencode({'log':'admin','pwd':'stagepass','wp-submit':'Log In','testcookie':'1'}).encode()),timeout=60).read()
    see="JSON.stringify({here:window.kunakiE2e||0,says:(document.querySelector('.kunaki-record-result')||{}).textContent||'',busy:!!document.querySelector('.kunaki-record .spinner.is-active'),field:!!(document.querySelector('.kunaki-record-id')||{}).disabled,button:!!(document.querySelector('.kunaki-record-button')||{}).disabled,retry:!!(document.querySelector('.kunaki-retry-button')||{}).disabled,url:location.href})"
    def look(c):
        try: return json.loads(c.js(see))
        except RuntimeError: return {'here':0}
    def settle(c):
        # What the box shows once the request has been answered, or the page has gone. Looked at once more a second later:
        # a form that is posted takes the page with it a moment after the key press.
        end=time.time()+30; v=look(c)
        while time.time()<end and v.get('here') and (v.get('busy') or not v.get('says')): time.sleep(0.2); v=look(c)
        time.sleep(1); return look(c)
    def typed(c,text): c.js("window.kunakiE2e=1; document.querySelector('.kunaki-record-result').textContent=''; var f=document.querySelector('.kunaki-record-id'); f.value="+json.dumps(text)+"; f.focus(); 1")
    c=None; a={}; e={}; sa=''; err=''
    try:
        c=Chrome()
        for k in jar: c.cmd('Network.setCookie',{'name':k.name,'value':k.value,'domain':'127.0.0.1','path':k.path})
        c.open(U); typed(c,'12<b>'); c.js("document.querySelector('.kunaki-record-button').click(); 1"); a=settle(c); sa=state()
        typed(c,f' {kid} '); c.enter(); e=settle(c)
    except Exception as x: err=repr(x)
    finally:
        if c: c.close()
    print('SCREEN',a.get('says')); print('SCREEN',e.get('says'))
    t('record_id: in a browser, a wrong ID and a click on Record ID shows the reason, and nothing is recorded',not err and a.get('here')==1 and 'letters, digits and hyphens' in a.get('says','') and not a.get('field') and not a.get('button') and not a.get('retry') and sa=='||yes',(err,a,sa))
    t('record_id: in a browser, Enter in the field records the ID, and the answer names it and the status Kunaki reports',not err and e.get('says','').startswith(f'Recorded under Kunaki order ID {kid}, which Kunaki reports as PROCESSING.') and state()==f'yes|{kid}|',(err,e,state()))
    t('record_id: in a browser, Enter does not post the order form, and the field, Record ID and Retry are then switched off',not err and e.get('here')==1 and e.get('url')==U and e.get('field') is True and e.get('button') is True and e.get('retry') is True,(err,e))
def page(p):
    # A page as the admin that admin() logged in: its status and its HTML. An error page is handed back, not raised.
    try: r=urllib.request.urlopen(B+p,timeout=60); return r.status,r.read().decode()
    except urllib.error.HTTPError as e: return e.code,e.read().decode(errors='replace')
def plugins_row(h=None):
    # The plugin's row on the Plugins page, as the admin that admin() logged in.
    h=page('/wp-admin/plugins.php')[1] if h is None else h; m=re.search(r'<tr[^>]*data-plugin="kunaki-woocommerce/kunaki-woocommerce.php".*?</tr>',h,re.S)
    return m.group(0) if m else ''
def updates_admin():
    row=plugins_row(); t('plugins page: with the update checker running the row offers "Check for updates" and has no note','puc_check_for_updates=1' in row and 'No update notices' not in row,row[-700:])
    # "Check for updates", clicked while the newest release has no ZIP. The library can only say it couldn't connect or is configured incorrectly.
    wp('eval','update_option("mock_github_release",array("tag"=>"v99.0.0","zip"=>false),false);')
    m=re.search(r'href="([^"]*puc_check_for_updates=1[^"]*)"',row); u=html.unescape(m.group(1)) if m else ''; u=u if u.startswith('http') else B+'/wp-admin/'+u
    h=urllib.request.urlopen(u,timeout=60).read().decode() if m else ''; n=re.findall(r'<div class="notice[^>]*>.*?</div>',h,re.S)
    t('plugins page: "Check for updates" while the newest release has no ZIP says that, and that nothing is wrong with the site','has no ZIP this plugin can install' in h and 'Nothing is wrong with this site' in h and 'configured incorrectly' not in h,n[:3] or h[:200])
    wp('option','delete','mock_github_release'); wp('option','delete','mock_github_log')
def damaged_library():
    # The library hooks its checker into WordPress while the checker is being built. One that stopped at a class it couldn't load
    # would stay hooked in, half-built, and every wp-admin request would fail. So the plugin first loads what the checker builds
    # every time (Kunaki_Updater::PARTS), and turns down a library that lacks any of it before anything is built.
    lib='/var/www/html/wp-content/plugins/kunaki-woocommerce/vendor/yahnis-elsts/plugin-update-checker/'
    sh=lambda c: subprocess.run(['docker','exec','-i','kunakistaging-cli-1','sh','-c',c],capture_output=True,text=True)
    files=json.loads(wp('eval','$l=dirname(WP_PLUGIN_DIR."/kunaki-woocommerce/".Kunaki_Updater::LIBRARY); $o=[]; foreach(Kunaki_Updater::PARTS as $c) $o[]=substr((new ReflectionClass($c))->getFileName(),strlen($l)+1); echo wp_json_encode($o);') or '[]')
    t('the plugin names five parts of the update library to load before the checker is built',len(files)==5,files)
    for f in files:
        sh(f'mv {lib}{f} {lib}{f}.gone')
        try:
            code,h=page('/wp-admin/plugins.php'); row=plugins_row(h)
            # The first thing a checker hooks as it is built, and its scheduled check.
            hooked=wp('eval','echo (int)has_filter("puc_is_slug_in_use-kunaki-woocommerce").(int)has_action("puc_cron_check_updates-kunaki-woocommerce");')
        finally: sh(f'mv {lib}{f}.gone {lib}{f}')
        t(f'a copy whose update library lacks {f}: wp-admin still loads, no checker is hooked in, and the row says it could not start',code==200 and hooked=='00' and 'No update notices: the update checker could not start (part of its library is missing' in row and 'puc_check_for_updates' not in row,(code,hooked,row[-400:] or h[:300]))
    row=plugins_row(); t('with those files back, the update checker runs again','puc_check_for_updates=1' in row and 'No update notices' not in row,row[-400:])
    # The other way round: with the library whole, building the checker loads no file of it that wasn't loaded beforehand. Run
    # where the plugin hasn't loaded yet, which takes WP-CLI. There the checker also builds its WP-CLI trigger, which is left
    # off the list on purpose: it comes after everything the checker's hooks read.
    code='$f=WP_PLUGIN_DIR."/kunaki-woocommerce/kunaki-woocommerce.php"; require dirname($f)."/includes/class-kunaki-updater.php"; $l=dirname(dirname($f)."/".Kunaki_Updater::LIBRARY); $in=function() use($l){ $o=[]; foreach(get_included_files() as $p){ if(0===strpos($p,$l)) $o[]=substr($p,strlen($l)+1); } return $o; }; $n=count($in()); Kunaki_Updater::load_library($f); $a=$in(); $ok=Kunaki_Updater::init($f); echo wp_json_encode([$n,count($a),$ok,(int)has_action("puc_cron_check_updates-kunaki-woocommerce"),array_values(array_diff($in(),$a))]);'
    r=json.loads(wp('eval',code,'--skip-plugins=kunaki-woocommerce') or 'null')
    t('building the checker loads no file of the library that the plugin had not loaded first, but the one only WP-CLI builds',isinstance(r,list) and r[0]==0 and r[1]>0 and r[2] is True and r[3]==1 and r[4]==['Puc/v6p0/WpCliCheckTrigger.php'],r)
def update_screen(tag):
    # WordPress's older update screen (update.php?action=upgrade-plugin) switches the plugin off before replacing its files, and
    # back on from an iframe the result page loads, both silently: neither the deactivation nor the activation hook runs.
    # Driven here as the admin would, with GitHub faked to offer the ZIP setup.sh built. Each run offers a newer tag (the ZIP
    # installs 99.0.0 every time), and puts this checkout's copy back afterwards.
    print('--- update on WordPress\'s older update screen')
    b=browser(); d=urllib.parse.urlencode({'log':'admin','pwd':'stagepass','wp-submit':'Log In','testcookie':'1'}).encode()
    b.open(B+'/wp-login.php',timeout=60).read(); b.open(urllib.request.Request(B+'/wp-login.php',data=d),timeout=60).read()
    def get(u):
        u=html.unescape(u); u=u if u.startswith('http') else B+'/wp-admin/'+u
        try: return b.open(u,timeout=120).read().decode(errors='replace')
        except urllib.error.HTTPError as e: return e.read().decode(errors='replace')
    def update(tag,iframe):
        wp('eval',f'update_option("mock_github_zip",WP_CONTENT_DIR."/e2e-zips/update.zip",false); update_option("mock_github_release",array("tag"=>"{tag}","zip"=>true),false); delete_site_option("external_updates-kunaki-woocommerce"); delete_site_transient("update_plugins");')
        m=re.search(r'href="([^"]*update\.php\?action=upgrade-plugin[^"]*kunaki-woocommerce[^"]*)"',get('plugins.php'))
        h=get(m.group(1)) if m else ''; f=re.search(r'<iframe[^>]*src="([^"]*action=activate-plugin[^"]*)"',h)
        if iframe and f: get(f.group(1))
        return bool(m),'Plugin updated successfully' in h,bool(f)
    active=lambda: wp('eval','echo (int)in_array("kunaki-woocommerce/kunaki-woocommerce.php",(array)get_option("active_plugins"),true);')=='1'
    window=lambda: json.loads(wp('option','get','kunaki_wc_catch_up','--format=json') or 'null')
    after=lambda: wp('eval','echo wp_json_encode([get_option("kunaki_wc_catch_up_notice"),get_option("kunaki_wc_catch_up_last_gap"),count(as_get_scheduled_actions(["hook"=>"kunaki_wc_send_alert","status"=>"pending","per_page"=>-1],"ids"))]);')
    send=lambda: wp('eval','do_action("kunaki_wc_retry_failed_orders"); foreach(as_get_scheduled_actions(["hook"=>"kunaki_wc_submit_order","status"=>"pending","per_page"=>-1],"ids") as $i) ActionScheduler::runner()->process_action($i,"s");')
    # Nothing waiting that a scan could send, and no record of an earlier gap.
    wp('eval','foreach(wc_get_orders(["status"=>["processing"],"limit"=>-1,"return"=>"ids"]) as $x) wc_get_order($x)->update_status("cancelled"); delete_option("kunaki_wc_catch_up"); delete_option("mock_kunaki_log"); update_option("mock_kunaki_mode","ok"); delete_option("kunaki_wc_circuit_breaker");')
    a0=after()
    r=update(f'v{tag}.0.0',True); st=window()
    t('update screen, completed: the update ran, and the result page loads the reactivation iframe',r==(True,True,True),r)
    t('update screen, completed: the plugin is active again',active())
    t('update screen, completed: the time it was off is on record, with a scan pending',isinstance(st,dict) and st.get('to',0)>=st.get('from',0)>0 and st.get('cursor')==0,st)
    send(); log=wp('option','get','mock_kunaki_log','--format=json')
    t('update screen, completed: the scan sends nothing, holds nothing and alerts nobody',after()==a0 and '<Order>' not in log,(a0,after(),log))
    r=update(f'v{tag+1}.0.0',False); st=window()
    t('update screen, cut short: the update ran, and the plugin is left inactive',r[:2]==(True,True) and not active(),r)
    t('update screen, cut short: the time it went off is on record',isinstance(st,dict) and sorted(st)==['from','off'] and st['off']>0,st)
    scen('screen_paid'); wp('plugin','activate','kunaki-woocommerce'); send(); oid=wp('option','get','stage_screen_order')
    o=wp('eval',f'echo wc_get_order({oid or 0})->get_meta("_kunaki_submitted");') if oid else ''
    t('update screen, cut short: an order paid while it was off is sent once the plugin is switched back on',o=='yes',(oid,o,window()))
    # This checkout's copy back in place of the 99.0.0 one, and no scan left pending for later checks.
    cp="cd /src && tar cf - --exclude=vendor --exclude=tests --exclude=.git --exclude=.claude --exclude=claude --exclude=claude.zip --exclude=.idea . | tar xf - -C /var/www/html/wp-content/plugins/kunaki-woocommerce"
    subprocess.run(['docker','exec','-i','kunakistaging-cli-1','sh','-c',cp])
    wp('eval','delete_option("kunaki_wc_catch_up"); delete_option("mock_github_release"); delete_option("mock_github_zip"); delete_option("mock_github_log"); delete_option("stage_screen_order"); delete_site_option("external_updates-kunaki-woocommerce"); delete_site_transient("update_plugins");')
    t('update screen: this checkout\'s copy is back, and active',active() and wp('eval','echo KUNAKI_WC_VERSION;') not in ('','99.0.0'))
def stampede():
    print('--- concurrent breaker: 8 real processes after cooldown')
    wp('option','update','mock_kunaki_mode','ok'); wp('eval','update_option("kunaki_wc_circuit_breaker",wp_json_encode(["state"=>"open","failure_count"=>5,"last_failure_at"=>time()-999,"opened_at"=>time()-999]),false);')
    T=time.time()+8
    code=f'time_sleep_until({T}); $r=(new Kunaki_Circuit_Breaker())->pre_request(); echo $r===true?"PROBE":"BLOCKED";'
    with cf.ThreadPoolExecutor(8) as e: out=list(e.map(lambda _:wp('eval',code),range(8)))
    t('exactly one of 8 got the probe',out.count('PROBE')==1,out); print('   ',out); wp('option','delete','kunaki_wc_circuit_breaker')
def uninstall():
    print('--- uninstall on real WP')
    oid=wp('eval','$o=wc_create_order(); $o->update_meta_data("_kunaki_order_id","KEEPME"); $o->update_meta_data("_kunaki_tracking_id","T1"); $o->save(); echo $o->get_id();')
    pid=str(ids['disc'])
    wp('option','update','kunaki_wc_alert_email_address','ops@example.com')
    gap=lambda: wp('option','get','kunaki_wc_catch_up_last_gap','--format=json'); g=gap()
    # The update checker: whether its check is scheduled, then whether what it stored is still there.
    upd=lambda: wp('eval','echo (int)(false!==wp_next_scheduled("puc_cron_check_updates-kunaki-woocommerce")).(int)(false!==get_site_option("external_updates-kunaki-woocommerce"));')
    u0=upd(); wp('plugin','deactivate','kunaki-woocommerce'); u1=upd(); wp('plugin','uninstall','kunaki-woocommerce'); u2=upd()
    t('deactivation unschedules the update check',u0=='11' and u1=='01',(u0,u1))
    t('uninstall removes what the update checker stored',u1=='01' and u2=='00',(u1,u2))
    t('default uninstall keeps the record of the last long break',g!='' and gap()==g,(g,gap()))
    t('uninstall removes alert settings',wp('option','get','kunaki_wc_alert_email_address')=='')
    t('default uninstall keeps order history',wp('eval',f'echo wc_get_order({oid})->get_meta("_kunaki_order_id");')=='KEEPME'); t('default uninstall keeps product link',wp('post','meta','get',pid,'_kunaki_product_id')=='PXSIMPLE01')
    t('default uninstall removes password',wp('option','get','kunaki_wc_password')=='')
    cp="mkdir -p wp-content/plugins/kunaki-woocommerce; cd /src && tar cf - --exclude=vendor --exclude=tests --exclude=.git --exclude=.claude --exclude=claude --exclude=claude.zip --exclude=.idea . | tar xf - -C /var/www/html/wp-content/plugins/kunaki-woocommerce"
    subprocess.run(['docker','exec','-i','kunakistaging-cli-1','sh','-c',cp]); wp('plugin','activate','kunaki-woocommerce')
    t('a quick delete and reinstall leaves that record as it was',g!='' and gap()==g,(g,gap()))
    # This copy has no vendor folder, like a git clone or GitHub's "Source code" archive.
    nolib=wp('eval','echo (int)in_array("kunaki-woocommerce/kunaki-woocommerce.php",(array)get_option("active_plugins"),true).(int)class_exists("Kunaki_Updater").(int)(false!==wp_next_scheduled("puc_cron_check_updates-kunaki-woocommerce"));')
    t('a copy without the update library still activates, and checks for nothing',nolib=='110',nolib)
    row=plugins_row(); t('and its row on the Plugins page says it shows no update notices, and what to install to get them','No update notices: this copy' in row and 'Install the ZIP from the latest GitHub release' in row and 'puc_check_for_updates' not in row,row[-700:])
    t('after reinstall the order is still linked',wp('eval',f'echo wc_get_order({oid})->get_meta("_kunaki_order_id");')=='KEEPME')
    wp('option','update','kunaki_wc_delete_data_on_uninstall','yes'); wp('plugin','deactivate','kunaki-woocommerce'); wp('plugin','uninstall','kunaki-woocommerce')
    t('opt-in uninstall removes order data',wp('eval',f'echo "[".wc_get_order({oid})->get_meta("_kunaki_order_id")."]";')=='[]',wp('eval',f'echo "[".wc_get_order({oid})->get_meta("_kunaki_order_id")."]";')); t('opt-in uninstall removes product link',wp('post','meta','get',pid,'_kunaki_product_id')=='')
    t('opt-in uninstall removes the record of the last long break',gap()=='',gap())
    t('opt-in option itself removed',wp('option','get','kunaki_wc_delete_data_on_uninstall')=='')
for mode in ['disable','enable']:
    # Sync first: disable refuses while orders are pending sync. Only enable takes --ignore-plugin-compatibility;
    # disable rejects it as an unknown parameter and leaves the site on HPOS.
    print(f'\n========== hpos {mode}'); print(wp('wc','hpos','sync')[:80], wp('wc','hpos',mode,*(['--ignore-plugin-compatibility'] if mode=='enable' else []))[-90:])
    want='hpos' if mode=='enable' else 'legacy'; got=wp('eval','echo \\Automattic\\WooCommerce\\Utilities\\OrderUtil::custom_orders_table_usage_is_enabled()?"hpos":"legacy";')
    t(f'order storage switched to {want}',got==want,got)
    wp('option','update','mock_kunaki_mode','ok'); clear()
    scen('queue'); scen('variation'); scen('sync')
    print('--- a status sync killed inside its save, on an order it moved out of Processing'); scen('sync_notes')
    print('--- tracking details from Kunaki in the customer email'); scen('tracking_text')
    scen('queries')
    oid=checkout_flow()
    if oid:
        o=wp('eval',f'$o=wc_get_order({oid}); if("processing"!==$o->get_status()){{$o->set_status("processing");$o->save();}} foreach(as_get_scheduled_actions(["hook"=>"kunaki_wc_submit_order","status"=>"pending","per_page"=>-1],"ids") as $i) ActionScheduler::runner()->process_action($i,"s"); $o=wc_get_order({oid}); echo $o->get_meta("_kunaki_submitted")."|".$o->get_meta("_kunaki_order_id");')
        t('order from block checkout is submitted to Kunaki',o.startswith('yes|KUN'),o)
    variations_cart(); country_flow()
    print('--- listeners that throw'); scen('listener')
    print('--- email and Slack alerts'); scen('alerts')
    print('--- deactivate with queued order'); scen('park'); t('outage is still flagged just before deactivation',wp('option','get','kunaki_wc_alert_outage_open')!='')
    wp('plugin','deactivate','kunaki-woocommerce'); scen('park2'); scen('alerts2'); wp('plugin','activate','kunaki-woocommerce'); scen('park3')
    scen('misc')
    print('--- catch up on orders paid while the plugin was inactive')
    wp('plugin','deactivate','kunaki-woocommerce'); st=json.loads(wp('option','get','kunaki_wc_catch_up','--format=json') or 'null')
    t('deactivation records when the plugin went inactive',isinstance(st,dict) and st.get('from',0)>0 and 'to' not in st,st)
    scen('catchup1'); wp('plugin','activate','kunaki-woocommerce'); st=json.loads(wp('option','get','kunaki_wc_catch_up','--format=json') or 'null')
    t('activation closes the window and leaves a scan pending',isinstance(st,dict) and st.get('to',0)>st.get('from',0)>0 and st.get('cursor')==0,st)
    gap=lambda: json.loads(wp('option','get','kunaki_wc_catch_up_last_gap','--format=json') or 'null'); g=gap()
    t('activation after 60 days inactive records the long break',isinstance(g,dict) and g.get('on',0)-g.get('off',0)>=86400,g)
    # Off and on again before the retry cron has run. The orders that waited through the long break have not been held yet.
    wp('plugin','deactivate','kunaki-woocommerce'); wp('plugin','activate','kunaki-woocommerce'); g2=gap(); st=json.loads(wp('option','get','kunaki_wc_catch_up','--format=json') or 'null')
    t('switching the plugin off and on straight after keeps the long break on record',isinstance(g,dict) and g2==g,(g,g2))
    t('and the scan for those 60 days is still pending',isinstance(st,dict) and st.get('to',0)-st.get('from',0)>=86400 and st.get('cursor')==0,st)
    scen('catchup2')
    print('--- refunds between payment and submission'); scen('refund')
    print('--- Retry while the retry cron has the order in its batch'); scen('double_retry')
    print('--- Retry on an order the retry cron is about to mark exhausted'); scen('retry_exhausted_race')
    print('--- the circuit breaker probes with a rate lookup while Kunaki stays down'); scen('probe_outage')
    print('--- one order Kunaki keeps failing, with the circuit open'); scen('probe_bad_order')
    print('--- Kunaki answers rate lookups but fails every order'); scen('probe_partial')
    print('--- Kunaki answers too slowly for a customer\'s rate lookup, in time for an order'); scen('probe_slow')
    print('--- a recovery check falls due after only the probe lookup has closed the circuit again'); scen('probe_relapse')
    print('--- the retry cron runs while a Retry is sending'); scen('retry_in_flight')
    print('--- an order cancelled while the retry cron has it in its batch'); scen('cancelled_mid_batch')
    print('--- a Retry killed while it waits for Kunaki'); scen('retry_killed')
    print('--- an automatic send killed while it waits for Kunaki'); scen('send_killed')
    print('--- the Kunaki order ID of an order Kunaki already has'); scen('record_id'); record_screen(); record_script()
    print('--- a held order moved back to Processing'); scen('held_status_change'); held_screen()
    print('--- a save that fails without throwing'); scen('save_lost')
    update_screen(100 if mode=='disable' else 200)
admin(); rest_api(); stampede()
print('--- update notices from GitHub releases'); scen('updates'); updates_admin(); damaged_library()
print('--- WP-CLI command on real install'); print(wp('kunaki','sync','--dry-run')[:300]); print(wp('kunaki','sync')[:300])
print('--- plugin compat'); print(wp('eval','echo wp_json_encode(\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil::get_compatible_plugins_for_feature("cart_checkout_blocks"));'))
uninstall()
print('\n--- debug.log (web requests)')
urllib.request.urlopen(B+'/?kunaki_e2e_log_check=1',timeout=60).read()
L=subprocess.run(['docker','exec','kunakistaging-wp-1','cat','/var/www/html/wp-content/debug.log'],capture_output=True,text=True).stdout
t('web requests are logged (sentinel line found)','kunaki-e2e-log-check' in L,len(L))
bad=[l for l in L.splitlines() if re.search(r'PHP (Fatal|Warning|Notice|Deprecated|Parse)',l) and re.search(r'kunaki',l,re.I)]
t('no PHP errors, warnings or notices from the plugin',not bad,'\n'.join(bad[:10]))
print('fatals: '+str(sum('PHP Fatal' in l for l in L.splitlines())))
