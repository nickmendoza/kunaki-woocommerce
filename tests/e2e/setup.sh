set -e
cd /var/www/html
wp core install --url=http://127.0.0.1:18088 --title=Stage --admin_user=admin --admin_password=stagepass --admin_email=a@example.test --skip-email >/dev/null
wp plugin install woocommerce --version=11.2.2 --activate >/dev/null 2>&1
# WooCommerce redirects to its setup wizard on the next admin_init after it is
# activated. WP-CLI 3 runs `wp plugin activate` in the admin context, so the
# redirect fired there and ended that command silently, with exit code 0 and
# the plugin left inactive. Nobody sees the wizard here: skip it.
wp transient delete _wc_activation_redirect >/dev/null 2>&1 || true
mkdir -p wp-content/plugins/kunaki-woocommerce wp-content/mu-plugins
cd /src && tar cf - --exclude=vendor --exclude=tests --exclude=.git --exclude=.claude --exclude=claude --exclude=claude.zip --exclude=.idea . | tar xf - -C /var/www/html/wp-content/plugins/kunaki-woocommerce
cd /var/www/html
# The update checker's library, as the release ZIP has it. The copy above leaves
# vendor out because a checkout's vendor folder also holds the test tools.
mkdir -p wp-content/plugins/kunaki-woocommerce/vendor
cp -R /src/vendor/yahnis-elsts wp-content/plugins/kunaki-woocommerce/vendor/
wp plugin activate kunaki-woocommerce >/dev/null
# A command that exits early can still report success, so check the result.
wp plugin is-active kunaki-woocommerce || { echo "setup: kunaki-woocommerce is not active after activation." >&2; exit 1; }
# The update the real update screen installs: this copy, labelled 99.0.0. It is
# under wp-content because the CLI and web containers share only that volume.
wp eval '$src=WP_PLUGIN_DIR."/kunaki-woocommerce"; $dir=WP_CONTENT_DIR."/e2e-zips"; wp_mkdir_p($dir);
 $z=new ZipArchive(); $z->open("$dir/update.zip",ZipArchive::CREATE|ZipArchive::OVERWRITE);
 foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src,FilesystemIterator::SKIP_DOTS)) as $f){ $rel="kunaki-woocommerce/".substr($f->getPathname(),strlen($src)+1); $c=file_get_contents($f->getPathname());
  if("kunaki-woocommerce/kunaki-woocommerce.php"===$rel){ $c=preg_replace("/^( \\* Version:\\s*)\\S+$/m","\${1}99.0.0",$c,1); $c=preg_replace("/define\\( .KUNAKI_WC_VERSION., .[^\x27]+. \\)/","define( \x27KUNAKI_WC_VERSION\x27, \x2799.0.0\x27 )",$c,1); }
  $z->addFromString($rel,$c); }
 $z->close(); echo "zip ok\n";'
wp rewrite structure '/%postname%/' >/dev/null
wp option update woocommerce_default_country 'US:NY' >/dev/null
wp option update woocommerce_coming_soon no >/dev/null
wp option update woocommerce_store_pages_only no >/dev/null
wp option update woocommerce_currency USD >/dev/null
wp option update woocommerce_cod_settings '{"enabled":"yes","title":"COD"}' --format=json >/dev/null
wp wc tool run install_pages --user=admin >/dev/null 2>&1 || true
wp option update kunaki_wc_user_id pub@example.test >/dev/null
wp option update kunaki_wc_password 'S3cret-Stage-Pw!' >/dev/null
wp eval '$z=WC_Shipping_Zones::get_zone(0); $z->add_shipping_method("kunaki_shipping");
 $p=new WC_Product_Simple(); $p->set_name("Disc"); $p->set_regular_price("10"); $p->set_status("publish"); $id=$p->save(); update_post_meta($id,"_kunaki_product_id","PXSIMPLE01");
 $v=new WC_Product_Variable(); $v->set_name("Album"); $v->set_status("publish"); $a=new WC_Product_Attribute(); $a->set_name("Format"); $a->set_options(["CD","DVD","Sticker"]); $a->set_variation(true); $a->set_visible(true); $v->set_attributes([$a]); $pid=$v->save();
 $ids=[]; foreach(["CD"=>"PXVARCD001","DVD"=>"PXVARDVD01","Sticker"=>""] as $o=>$k){$x=new WC_Product_Variation(); $x->set_parent_id($pid); $x->set_attributes(["format"=>$o]); $x->set_regular_price("12"); $x->set_status("publish"); $vid=$x->save(); if($k) update_post_meta($vid,"_kunaki_product_id",$k); $ids[$o]=$vid;}
 update_option("stage_ids",["disc"=>$id,"album"=>$pid,"var"=>$ids]); echo "ok\n";'
cp /tmp/kunaki-mock.php wp-content/mu-plugins/ 
