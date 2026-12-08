<?php
if (!defined('ABSPATH')) exit;
class M2Labs_BrokenLinks_Plugin {
    private static $instance;
    public static function instance(){ return self::$instance ?: (self::$instance=new self()); }
    public static function activate(){
        $result = self::install_schema();
        if (is_wp_error($result)) wp_die(esc_html($result->get_error_message()));
        self::settings();
    }
    private function __construct(){
        if (!$this->maybe_upgrade()) return;
        add_action('admin_menu',[$this,'menu']);
        add_action('network_admin_menu',[$this,'network_menu']);
        add_action('admin_enqueue_scripts',[$this,'assets']);
        add_action('wp_ajax_m2labs_brokenlinks_scan_batch',[$this,'ajax_scan_batch']);
        add_action('wp_ajax_m2labs_brokenlinks_replace',[$this,'ajax_replace']);
        add_action('wp_ajax_m2labs_brokenlinks_find_replacements',[$this,'ajax_find_replacements']);
        add_action('wp_ajax_m2labs_brokenlinks_replace_everywhere',[$this,'ajax_replace_everywhere']);
        add_action('wp_ajax_m2labs_brokenlinks_quick_redirect',[$this,'ajax_quick_redirect']);
        add_action('admin_post_m2labs_brokenlinks_export_csv',[$this,'export_csv']);
        add_action('admin_post_m2labs_brokenlinks_export_excel',[$this,'export_excel']);
        add_action('template_redirect',[$this,'handle_redirects'],1);
        add_action('template_redirect',[$this,'log_404'],999);
        add_action('admin_post_m2labs_brokenlinks_save_redirect',[$this,'save_redirect']);
        add_action('admin_post_m2labs_brokenlinks_delete_redirect',[$this,'delete_redirect']);
        add_action('admin_post_m2labs_brokenlinks_clear_404',[$this,'clear_404']);
        add_action('admin_post_m2labs_brokenlinks_save_redirect_settings',[$this,'save_redirect_settings']);
        add_action('admin_post_m2labs_brokenlinks_toggle_redirect',[$this,'toggle_redirect']);
        add_action('admin_post_m2labs_brokenlinks_import_detected_redirects',[$this,'import_detected_redirects']);
        add_action('admin_post_m2labs_brokenlinks_import_legacy_redirects',[$this,'import_legacy_redirects']);
        add_action('admin_post_m2labs_brokenlinks_export_legacy_redirects',[$this,'export_legacy_redirects']);
        add_action('admin_post_m2labs_brokenlinks_export_redirects',[$this,'export_redirects']);
        add_action('admin_post_m2labs_brokenlinks_import_legacy_fallback',[$this,'import_legacy_fallback']);
    }
    private static function table(){ global $wpdb; return $wpdb->base_prefix.'m2labs_brokenlinks_links'; }
    private static function redirects_table(){ global $wpdb; return $wpdb->base_prefix.'m2labs_brokenlinks_redirects'; }
    private static function logs_table(){ global $wpdb; return $wpdb->base_prefix.'m2labs_brokenlinks_404_logs'; }

    private static function table_exists($table) {
        global $wpdb;
        return $table === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    }

    private static function migrate_tables() {
        global $wpdb;
        $renames = [];
        foreach (['links', 'redirects', '404_logs'] as $suffix) {
            $old = $wpdb->base_prefix . 'mbl_' . $suffix;
            $new = $wpdb->base_prefix . 'm2labs_brokenlinks_' . $suffix;
            if (!self::table_exists($old)) continue;
            if (self::table_exists($new)) {
                // Never overwrite either dataset when a previous partial/manual migration exists.
                return new WP_Error('m2labs_brokenlinks_migration_conflict', 'Both legacy and new BrokenLinks tables exist. Back up and reconcile the tables before retrying. No tables were overwritten.');
            }
            $renames[] = '`' . $old . '` TO `' . $new . '`';
        }
        // One atomic rename preserves IDs, redirects, hits and scan records without copying or deleting rows.
        if ($renames && false === $wpdb->query('RENAME TABLE ' . implode(', ', $renames))) {
            return new WP_Error('m2labs_brokenlinks_migration_failed', 'BrokenLinks could not migrate its legacy tables. Existing data was retained.');
        }
        return true;
    }

    private static function install_schema() {
        $result = self::migrate_tables();
        if (is_wp_error($result)) return $result;
        self::create_table();
        self::create_redirect_tables();
        global $wpdb;
        foreach ([self::table() => ['id','blog_id','post_id','status'], self::redirects_table() => ['id','blog_id','source_path','origin','last_hit'], self::logs_table() => ['id','blog_id','request_path','last_seen']] as $table => $required) {
            if (!self::table_exists($table)) return new WP_Error('m2labs_brokenlinks_schema_failed', 'BrokenLinks could not create its database tables.');
            $columns = $wpdb->get_col("SHOW COLUMNS FROM $table", 0);
            if (array_diff($required, (array)$columns)) return new WP_Error('m2labs_brokenlinks_schema_failed', 'BrokenLinks database columns could not be upgraded.');
        }
        // Shared base-prefix tables have one schema version, independent of the current subsite.
        update_site_option('m2labs_brokenlinks_db_version', M2LABS_BROKENLINKS_VERSION);
        return true;
    }

    private function maybe_upgrade() {
        if (get_site_option('m2labs_brokenlinks_db_version') === M2LABS_BROKENLINKS_VERSION) return true;
        $result = self::install_schema();
        if (is_wp_error($result)) {
            add_action('admin_notices', function() use ($result) { echo '<div class="notice notice-error"><p>' . esc_html($result->get_error_message()) . '</p></div>'; });
            add_action('network_admin_notices', function() use ($result) { echo '<div class="notice notice-error"><p>' . esc_html($result->get_error_message()) . '</p></div>'; });
            return false;
        }
        return true;
    }

    private static function settings() {
        $settings = get_option('m2labs_brokenlinks_redirect_settings', null);
        if (null === $settings) {
            // Lazy per-site migration also covers subsites not visited during network activation.
            $settings = get_option('mbl_redirect_settings', []);
            if (!is_array($settings)) $settings = [];
            add_option('m2labs_brokenlinks_redirect_settings', $settings, '', false);
        }
        return is_array($settings) ? $settings : [];
    }

    public static function create_redirect_tables(){
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $cc=$wpdb->get_charset_collate(); $r=self::redirects_table(); $l=self::logs_table();
        dbDelta("CREATE TABLE $r (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            blog_id bigint(20) unsigned NOT NULL DEFAULT 1,
            source_path varchar(700) NOT NULL,
            target_url text NOT NULL,
            redirect_code smallint(5) unsigned NOT NULL DEFAULT 301,
            hits bigint(20) unsigned NOT NULL DEFAULT 0,
            enabled tinyint(1) NOT NULL DEFAULT 1,
            origin varchar(40) NOT NULL DEFAULT 'managed',
            last_hit datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY blog_source (blog_id,source_path(190)),
            KEY enabled (enabled),
            KEY origin (origin)
        ) $cc;");
        dbDelta("CREATE TABLE $l (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            blog_id bigint(20) unsigned NOT NULL DEFAULT 1,
            request_path varchar(700) NOT NULL,
            referrer text,
            user_agent text,
            ip_hash varchar(64) DEFAULT NULL,
            hits bigint(20) unsigned NOT NULL DEFAULT 1,
            first_seen datetime NOT NULL,
            last_seen datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY blog_path (blog_id,request_path(190)),
            KEY last_seen (last_seen)
        ) $cc;");
    }

    public static function create_table(){
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $t=self::table(); $cc=$wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $t (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            blog_id bigint(20) unsigned NOT NULL DEFAULT 1,
            post_id bigint(20) unsigned NOT NULL,
            source_title text NOT NULL,
            source_url text NOT NULL,
            link_url text NOT NULL,
            final_url text,
            http_code smallint(5) unsigned NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'unknown',
            suggestion text,
            anchor_text text,
            checked_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY blog_post (blog_id,post_id),
            KEY status (status)
        ) $cc;");
    }

    public function menu(){ add_management_page('M2Labs BrokenLinks','BrokenLinks','manage_options','micevski-brokenlinks',[$this,'page']); }
    public function network_menu(){ add_menu_page('M2Labs BrokenLinks','BrokenLinks','manage_network_options','micevski-brokenlinks',[$this,'page'],'dashicons-admin-links',81); }
    public function assets($hook){ if(strpos($hook,'micevski-brokenlinks')===false) return; wp_enqueue_style('m2labs_brokenlinks',M2LABS_BROKENLINKS_URL.'assets/admin.css',[],M2LABS_BROKENLINKS_VERSION); wp_enqueue_script('m2labs_brokenlinks',M2LABS_BROKENLINKS_URL.'assets/admin.js',['jquery'],M2LABS_BROKENLINKS_VERSION,true); wp_localize_script('m2labs_brokenlinks','M2LABS_BROKENLINKS',['ajax'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('m2labs_brokenlinks'),'network'=>is_network_admin()?1:0]); }
    /**
     * WordPress loads blog switching functions only for Multisite.
     * Each Multisite switch is paired with restore_site(), including same-site switches.
     */
    private function switch_site($site_id) {
        if (is_multisite()) {
            switch_to_blog((int) $site_id);
        }
    }

    private function restore_site() {
        if (is_multisite()) {
            restore_current_blog();
        }
    }

    private function can_manage_site($site_id){
        if((int)$site_id === (int)get_current_blog_id()){
            return current_user_can('manage_options') || current_user_can('manage_network_options');
        }
        if(!is_multisite() || !current_user_can('manage_network_options')){
            return false;
        }
        $site=get_site($site_id);
        return $site && (int)$site->network_id === (int)get_current_network_id();
    }

    private function require_admin($nonce, $ajax = false) {
        if (!current_user_can('manage_options') && !current_user_can('manage_network_options')) {
            if ($ajax) wp_send_json_error('Permission denied', 403);
            wp_die('Permission denied', '', ['response' => 403]);
        }
        if ($ajax) check_ajax_referer($nonce, 'nonce');
        else check_admin_referer($nonce);
    }

    private function scope_condition() {
        // Used for global tables: a network administrator can access only this network's sites.
        $ids = [get_current_blog_id()];
        if (is_multisite() && current_user_can('manage_network_options')) {
            $ids = get_sites(['number'=>0, 'network_id'=>get_current_network_id(), 'fields'=>'ids']);
        }
        return 'blog_id IN (' . implode(',', array_map('absint', $ids ?: [0])) . ')';
    }

    private function sites(){
        if(is_multisite() && current_user_can('manage_network_options')) return get_sites(['number'=>0,'network_id'=>get_current_network_id(),'deleted'=>0,'spam'=>0,'archived'=>0]);
        return [(object)['blog_id'=>get_current_blog_id(),'domain'=>wp_parse_url(home_url(),PHP_URL_HOST),'path'=>'/']];
    }
    public function page(){ if(!current_user_can(is_network_admin()?'manage_network_options':'manage_options')) return; global $wpdb; $t=self::table(); $sites=$this->sites();
        $filter=isset($_GET['m2labs_brokenlinks_status'])?sanitize_key($_GET['m2labs_brokenlinks_status']):'all';
        $bid=isset($_GET['m2labs_brokenlinks_blog'])?absint($_GET['m2labs_brokenlinks_blog']):0;
        if(!is_network_admin()) $bid=get_current_blog_id();
        $scope=' WHERE '.$this->scope_condition(); if ($bid) { if (!$this->can_manage_site($bid)) wp_die('Permission denied'); $scope.=$wpdb->prepare(' AND blog_id=%d',$bid); }
        $where=$this->scope_condition(); $args=[]; if($filter!=='all'){ $where.=' AND status=%s'; $args[]=$filter; } if($bid){$where.=' AND blog_id=%d';$args[]=$bid;}
        $sql="SELECT * FROM $t WHERE $where ORDER BY FIELD(status,'broken','error','redirect','ok'), id DESC LIMIT 1000"; $rows=$args?$wpdb->get_results($wpdb->prepare($sql,$args)):$wpdb->get_results($sql);
        $counts=$wpdb->get_results("SELECT status,COUNT(*) c FROM $t$scope GROUP BY status",OBJECT_K); $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $t$scope");
        ?>
        <div class="wrap m2labs-bl-wrap"><div class="m2labs-bl-hero"><div class="m2labs-bl-hero-grid"></div><div class="m2labs-bl-brand-lockup"><img class="m2labs-bl-logo" src="<?php echo esc_url(M2LABS_BROKENLINKS_URL.'assets/M2LabsLogo.png');?>" alt="M2Labs"><a class="m2labs-bl-wordmark" href="https://ranklens.si/" target="_blank" rel="noopener">M2<strong>Labs</strong></a><span class="m2labs-bl-product">BrokenLinks</span></div><div class="m2labs-bl-hero-copy"><h1>Broken links. Clean redirects. Better structure.</h1><p>Scan internal links, resolve redirects and monitor 404 traffic from one controlled workspace.</p></div><div class="m2labs-bl-version">v<?php echo esc_html(M2LABS_BROKENLINKS_VERSION);?></div></div>
        <?php $tab=isset($_GET['m2labs_brokenlinks_tab'])?sanitize_key($_GET['m2labs_brokenlinks_tab']):'scanner'; ?>
        <nav class="nav-tab-wrapper m2labs-bl-tabs"><a class="nav-tab <?php echo $tab==='scanner'?'nav-tab-active':'';?>" href="<?php echo esc_url(add_query_arg('m2labs_brokenlinks_tab','scanner'));?>">Broken Links</a><a class="nav-tab <?php echo $tab==='redirects'?'nav-tab-active':'';?>" href="<?php echo esc_url(add_query_arg('m2labs_brokenlinks_tab','redirects'));?>">Redirects</a><a class="nav-tab <?php echo $tab==='404'?'nav-tab-active':'';?>" href="<?php echo esc_url(add_query_arg('m2labs_brokenlinks_tab','404'));?>">404 Monitor</a><a class="nav-tab <?php echo $tab==='settings'?'nav-tab-active':'';?>" href="<?php echo esc_url(add_query_arg('m2labs_brokenlinks_tab','settings'));?>">Settings</a></nav>
        <?php if($tab==='redirects'){ $this->redirects_page(); echo '</div>'; return; } if($tab==='404'){ $this->logs_page(); echo '</div>'; return; } if($tab==='settings'){ $this->settings_page(); echo '</div>'; return; } ?>
        <div class="m2labs-bl-cards">
          <?php foreach(['all'=>'Scanned links','broken'=>'Broken','redirect'=>'Redirects','ok'=>'OK','error'=>'Errors'] as $k=>$label): $n=$k==='all'?$total:(isset($counts[$k])?(int)$counts[$k]->c:0); ?><div class="m2labs-bl-card"><strong><?php echo $n;?></strong><span><?php echo esc_html($label);?></span></div><?php endforeach;?>
        </div>
        <div class="m2labs-bl-toolbar">
          <select id="m2labs-bl-site"><option value="0">All sites</option><?php foreach($sites as $s): $id=(int)$s->blog_id; $this->switch_site($id); $name=get_bloginfo('name').' — '.home_url('/'); $this->restore_site(); ?><option value="<?php echo $id;?>"><?php echo esc_html($name);?></option><?php endforeach;?></select>
          <button class="button button-primary" id="m2labs-bl-scan">Scan / Rescan</button><span id="m2labs-bl-progress"></span>
          <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=m2labs_brokenlinks_export_csv'),'m2labs_brokenlinks_export'));?>">Export CSV</a>
          <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=m2labs_brokenlinks_export_excel'),'m2labs_brokenlinks_export'));?>">Export Excel</a>
        </div>
        <div class="m2labs-bl-filters"><?php foreach(['all','broken','redirect','error','ok'] as $f): ?><a class="<?php echo $filter===$f?'active':'';?>" href="<?php echo esc_url(add_query_arg('m2labs_brokenlinks_status',$f));?>"><?php echo esc_html(ucfirst($f));?></a><?php endforeach;?></div>
        <table class="widefat striped m2labs-bl-table"><thead><tr><th>Status</th><th>Site / Source</th><th>Link</th><th>Final URL / Suggested replacement</th><th>Action</th></tr></thead><tbody>
        <?php if(!$rows):?><tr><td colspan="5">No scan results yet. Run a scan.</td></tr><?php endif; foreach($rows as $r): $this->switch_site((int)$r->blog_id); $edit=get_edit_post_link((int)$r->post_id,''); $site=get_bloginfo('name'); $this->restore_site(); ?>
        <tr><td><span class="m2labs-bl-status m2labs-bl-<?php echo esc_attr($r->status);?>"><?php echo esc_html(strtoupper($r->status));?> <?php echo $r->http_code?'('.(int)$r->http_code.')':'';?></span></td>
        <td><strong><?php echo esc_html($site);?></strong><br><a href="<?php echo esc_url($r->source_url);?>" target="_blank"><?php echo esc_html($r->source_title);?></a></td>
        <td><code><?php echo esc_html($r->link_url);?></code><?php if($r->anchor_text):?><br><small>Anchor: <?php echo esc_html($r->anchor_text);?></small><?php endif;?></td>
        <td><?php if($r->final_url && $r->final_url!==$r->link_url):?><div><b>Final:</b> <code><?php echo esc_html($r->final_url);?></code></div><?php endif;?><?php if($r->suggestion): $sd=$this->score_candidate($r->link_url,$r->suggestion,$r->anchor_text);?><div class="m2labs-bl-suggest"><b>Suggested:</b> <code><?php echo esc_html($r->suggestion);?></code> <span class="m2labs-bl-confidence m2labs-bl-confidence-<?php echo esc_attr($sd['level']);?>"><?php echo (int)$sd['score'];?>% <?php echo esc_html($sd['label']);?></span></div><?php endif;?></td>
        <td class="m2labs-bl-actions"><?php if($edit):?><a class="button button-small" href="<?php echo esc_url($edit);?>">Edit Post</a><?php endif;?> <?php $replacement=$r->status==='redirect'?$r->final_url:$r->suggestion; if($replacement):?><button class="button button-small m2labs-bl-replace" data-id="<?php echo (int)$r->id;?>" data-new="<?php echo esc_attr($replacement);?>">Replace</button><?php endif;?><?php if(in_array($r->status,['broken','error','redirect'],true)):?><button class="button button-small m2labs-bl-quick-fix" data-id="<?php echo (int)$r->id;?>">Quick Fix</button><?php endif;?></td></tr>
        <?php endforeach;?></tbody></table>
        <p class="description">Replace link always requires confirmation. No content is changed automatically.</p></div><?php
    }
    public function ajax_scan_batch(){ $this->require_admin('m2labs_brokenlinks', true);
        if (!class_exists('DOMDocument')) wp_send_json_error('The PHP DOM extension is required for link scanning. Ask your hosting provider to enable it.', 400);
        $blog=absint($_POST['blog_id']??0); $offset=absint($_POST['offset']??0); $batch=10; $network=!empty($_POST['network']);
        if(($network && !current_user_can('manage_network_options')) ||
            ($blog && !$this->can_manage_site($blog))){
            wp_send_json_error('Permission denied',403);
        }
        $ids=[]; if(is_multisite() && $network && !$blog){ foreach(get_sites(['number'=>0,'network_id'=>get_current_network_id(),'deleted'=>0,'spam'=>0,'archived'=>0]) as $s)$ids[]=(int)$s->blog_id; } else $ids[]= $blog ?: get_current_blog_id();
        $flat=[]; foreach($ids as $b){ $this->switch_site($b); $posts=get_posts(['post_type'=>['post','page'],'post_status'=>'publish','numberposts'=>-1,'fields'=>'ids','orderby'=>'ID','order'=>'ASC']); foreach($posts as $p)$flat[]=[$b,$p]; $this->restore_site(); }
        $total=count($flat); $slice=array_slice($flat,$offset,$batch); if($offset===0){ global $wpdb; $t=self::table(); foreach($ids as $site_id) $wpdb->delete($t,['blog_id'=>$site_id]); }
        foreach($slice as [$b,$p]) $this->scan_post($b,$p);
        wp_send_json_success(['next'=>$offset+count($slice),'total'=>$total,'done'=>($offset+count($slice)) >= $total]);
    }
    private function scan_post($blog_id,$post_id){ global $wpdb; $this->switch_site($blog_id); $post=get_post($post_id); if(!$post){$this->restore_site();return;} $home=wp_parse_url(home_url('/'),PHP_URL_HOST); $links=$this->extract_links($post->post_content); $seen=[];
        foreach($links as $l){ $raw=html_entity_decode(trim($l['url'])); if(isset($seen[$raw]))continue; $seen[$raw]=1; if(!$this->is_internal_http($raw,$home))continue; $url=$this->absolute($raw); $res=$this->check($url); $suggest=''; if(in_array($res['status'],['broken','error'],true)) $suggest=$this->suggest($url); $wpdb->insert(self::table(),['blog_id'=>$blog_id,'post_id'=>$post_id,'source_title'=>get_the_title($post_id),'source_url'=>get_permalink($post_id),'link_url'=>$url,'final_url'=>$res['final'],'http_code'=>$res['code'],'status'=>$res['status'],'suggestion'=>$suggest,'anchor_text'=>$l['anchor'],'checked_at'=>current_time('mysql')]); }
        $this->restore_site();
    }
    private function extract_links($html){ $out=[]; if(!class_exists('DOMDocument')) return $out; libxml_use_internal_errors(true); $d=new DOMDocument(); $d->loadHTML('<?xml encoding="utf-8" ?>'.$html); foreach($d->getElementsByTagName('a') as $a){ if(!$a->hasAttribute('href'))continue; $out[]=['url'=>$a->getAttribute('href'),'anchor'=>trim($a->textContent)]; } libxml_clear_errors(); return $out; }
    private function is_internal_http($u,$home){ if(!$u || $u[0]==='#' || preg_match('~^(mailto:|tel:|javascript:|viber:|sms:|whatsapp:)~i',$u))return false; if(strpos($u,'//')===0)$u='https:'.$u; $scheme=wp_parse_url($u,PHP_URL_SCHEME); if($scheme && !in_array(strtolower($scheme),['http','https'],true))return false; $host=wp_parse_url($u,PHP_URL_HOST); return !$host || strtolower(preg_replace('/^www\./','',$host))===strtolower(preg_replace('/^www\./','',$home)); }
    private function absolute($u){ if(strpos($u,'//')===0)return (is_ssl()?'https:':'http:').$u; if(!wp_parse_url($u,PHP_URL_HOST)) return home_url('/'.ltrim($u,'/')); return $u; }
    private function check($url){ $args=['timeout'=>12,'redirection'=>0,'user-agent'=>'M2Labs BrokenLinks/'.M2LABS_BROKENLINKS_VERSION]; $r=wp_safe_remote_head($url,$args); if(is_wp_error($r) || !wp_remote_retrieve_response_code($r)){ $r=wp_safe_remote_get($url,array_merge($args,['limit_response_size'=>1024])); }
        if(is_wp_error($r))return ['code'=>0,'status'=>'error','final'=>'']; $c=(int)wp_remote_retrieve_response_code($r); $loc=wp_remote_retrieve_header($r,'location'); $final=''; if($c>=300&&$c<400&&$loc){ $final=$this->absolute($loc); $rr=wp_safe_remote_get($final,['timeout'=>12,'redirection'=>5,'limit_response_size'=>1024,'user-agent'=>'M2Labs BrokenLinks/'.M2LABS_BROKENLINKS_VERSION]); if(is_wp_error($rr)){ $final=''; } return ['code'=>$c,'status'=>'redirect','final'=>$final]; }
        if($c>=200&&$c<300)return ['code'=>$c,'status'=>'ok','final'=>$url]; if($c===404||$c===410)return ['code'=>$c,'status'=>'broken','final'=>'']; return ['code'=>$c,'status'=>$c>=400?'error':'ok','final'=>$url]; }
    private function norm_words($v){ $v=remove_accents(strtolower(rawurldecode((string)$v))); $v=preg_replace('~https?://[^/]+~',' ',$v); $v=preg_replace('/[^a-z0-9]+/',' ',$v); return trim(preg_replace('/\s+/',' ',$v)); }
    private function score_candidate($broken,$candidate,$anchor=''){ $a=$this->norm_words(wp_parse_url($broken,PHP_URL_PATH)); $b=$this->norm_words(wp_parse_url($candidate,PHP_URL_PATH)); similar_text($a,$b,$slugpct); $aw=array_values(array_filter(explode(' ',$a),fn($x)=>strlen($x)>2)); $bw=array_values(array_filter(explode(' ',$b),fn($x)=>strlen($x)>2)); $overlap=$aw?count(array_intersect($aw,$bw))/count(array_unique($aw))*100:0; $anchorScore=0; if($anchor){ $an=array_values(array_filter(explode(' ',$this->norm_words($anchor)),fn($x)=>strlen($x)>2)); $anchorScore=$an?count(array_intersect($an,$bw))/count(array_unique($an))*100:0; } $score=(int)round(min(100,$slugpct*.55+$overlap*.35+$anchorScore*.10)); $level=$score>=90?'high':($score>=70?'medium':'low'); $label=$score>=90?'High confidence':($score>=70?'Possible match':'Low confidence'); return ['score'=>$score,'level'=>$level,'label'=>$label]; }
    private function replacement_candidates($url,$anchor='', $limit=5){ $path=trim((string)wp_parse_url($url,PHP_URL_PATH),'/'); $slug=basename($path); $tokens=array_values(array_filter(explode('-',sanitize_title($slug)),fn($x)=>strlen($x)>3)); $search=implode(' ',array_slice($tokens,0,5)); $args=['post_type'=>['post','page'],'post_status'=>'publish','posts_per_page'=>30,'orderby'=>'relevance']; if($search)$args['s']=$search; $q=new WP_Query($args); if(!$q->posts && $tokens){ $args['s']=$tokens[0]; $q=new WP_Query($args); } $out=[]; foreach($q->posts as $p){ $candidate=get_permalink($p); if(untrailingslashit($candidate)===untrailingslashit($url))continue; $sc=$this->score_candidate($url,$candidate,$anchor); $out[]=['url'=>$candidate,'title'=>get_the_title($p),'score'=>$sc['score'],'level'=>$sc['level'],'label'=>$sc['label']]; } usort($out,fn($x,$y)=>$y['score']<=>$x['score']); return array_slice($out,0,$limit); }
    private function suggest($url){ $c=$this->replacement_candidates($url,'',1); return ($c && $c[0]['score']>=55)?$c[0]['url']:''; }
    public function ajax_replace(){ $this->require_admin('m2labs_brokenlinks', true); global $wpdb; $id=absint($_POST['id']??0); $new=esc_url_raw(isset($_POST['new_url']) && is_string($_POST['new_url']) ? wp_unslash($_POST['new_url']) : '', ['http','https']); $r=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE id=%d',$id)); if(!$r||!$new)wp_send_json_error('Invalid request'); if(!$this->can_manage_site((int)$r->blog_id))wp_send_json_error('Permission denied',403); $this->switch_site((int)$r->blog_id); $p=get_post((int)$r->post_id); if(!$p){$this->restore_site();wp_send_json_error('Post not found');} if(!current_user_can('edit_post',$p->ID)){$this->restore_site();wp_send_json_error('Permission denied',403);} $updated=str_replace($r->link_url,$new,$p->post_content,$count); if(!$count){ $rel=wp_make_link_relative($r->link_url); $updated=str_replace($rel,$new,$p->post_content,$count); } if(!$count){$this->restore_site();wp_send_json_error('Exact URL not found in content');} $ok=wp_update_post(['ID'=>$p->ID,'post_content'=>$updated],true); $this->restore_site(); if(is_wp_error($ok))wp_send_json_error($ok->get_error_message()); wp_send_json_success(['replaced'=>$count]); }
    public function ajax_find_replacements(){ $this->require_admin('m2labs_brokenlinks', true); global $wpdb; $id=absint($_POST['id']??0); $r=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE id=%d',$id)); if(!$r)wp_send_json_error('Link not found'); if(!$this->can_manage_site((int)$r->blog_id))wp_send_json_error('Permission denied',403); $this->switch_site((int)$r->blog_id); $c=$this->replacement_candidates($r->link_url,$r->anchor_text,6); $this->restore_site(); $uses=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.self::table().' WHERE blog_id=%d AND link_url=%s',$r->blog_id,$r->link_url)); wp_send_json_success(['current'=>$r->link_url,'anchor'=>$r->anchor_text,'candidates'=>$c,'uses'=>$uses,'suggested'=>$r->suggestion]); }
    private function replace_in_post($post_id,$old,$new){ $p=get_post($post_id); if(!$p || !current_user_can('edit_post',$post_id))return 0; $content=$p->post_content; $updated=str_replace($old,$new,$content,$count); if(!$count){$rel=wp_make_link_relative($old);$updated=str_replace($rel,$new,$content,$count);} if(!$count)return 0; $ok=wp_update_post(['ID'=>$p->ID,'post_content'=>$updated],true); return is_wp_error($ok)?0:$count; }
    public function ajax_replace_everywhere(){ $this->require_admin('m2labs_brokenlinks', true); global $wpdb; $id=absint($_POST['id']??0); $new=esc_url_raw(isset($_POST['new_url']) && is_string($_POST['new_url']) ? wp_unslash($_POST['new_url']) : '', ['http','https']); $r=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE id=%d',$id)); if(!$r||!$new)wp_send_json_error('Invalid request'); if(!$this->can_manage_site((int)$r->blog_id))wp_send_json_error('Permission denied',403); $rows=$wpdb->get_results($wpdb->prepare('SELECT DISTINCT post_id FROM '.self::table().' WHERE blog_id=%d AND link_url=%s',$r->blog_id,$r->link_url)); $this->switch_site((int)$r->blog_id); $posts=0;$replaced=0; foreach($rows as $x){$n=$this->replace_in_post((int)$x->post_id,$r->link_url,$new); if($n){$posts++;$replaced+=$n;}} $this->restore_site(); if(!$replaced)wp_send_json_error('Exact URL not found in content'); wp_send_json_success(['replaced'=>$replaced,'posts'=>$posts]); }
    public function ajax_quick_redirect(){ $this->require_admin('m2labs_brokenlinks', true); global $wpdb; $id=absint($_POST['id']??0); $new=esc_url_raw(isset($_POST['new_url']) && is_string($_POST['new_url']) ? wp_unslash($_POST['new_url']) : '', ['http','https']); $r=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE id=%d',$id)); if(!$r||!$new)wp_send_json_error('Invalid request'); if(!$this->can_manage_site((int)$r->blog_id))wp_send_json_error('Permission denied',403); $path='/'.ltrim((string)wp_parse_url($r->link_url,PHP_URL_PATH),'/'); $now=current_time('mysql'); $data=['blog_id'=>(int)$r->blog_id,'source_path'=>$path,'target_url'=>$new,'redirect_code'=>301,'enabled'=>1,'origin'=>'quick-fix','updated_at'=>$now]; $existing=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.self::redirects_table().' WHERE blog_id=%d AND source_path=%s',$r->blog_id,$path)); if($existing)$ok=$wpdb->update(self::redirects_table(),$data,['id'=>$existing]); else {$data['created_at']=$now;$ok=$wpdb->insert(self::redirects_table(),$data);} if($ok===false)wp_send_json_error($wpdb->last_error?:'Could not create redirect'); wp_send_json_success(['path'=>$path]); }
    private function current_path(){
        if (!isset($_SERVER['REQUEST_URI']) || !is_string($_SERVER['REQUEST_URI'])) return '';
        $uri = wp_unslash($_SERVER['REQUEST_URI']);
        if (strlen($uri) > 4096 || preg_match('/[\x00-\x20\x7f]/', $uri) || substr($uri,0,1) !== '/' || substr($uri,0,2) === '//') return '';
        $path = wp_parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') return '';
        // Decode exactly once, then reject encoded control characters and malformed path delimiters.
        $path = rawurldecode($path);
        if (preg_match('/[\x00-\x1f\x7f\\\\?#<>]/', $path) || strlen($path)>700) return '';
        $clean = sanitize_text_field($path);
        if ($clean !== $path) return '';
        return '/' . ltrim($clean, '/');
    }

    private function client_ip() {
        if (!isset($_SERVER['REMOTE_ADDR']) || !is_string($_SERVER['REMOTE_ADDR'])) return '';
        $ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']));
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    /** Atomic, bounded-state rolling-window quotas. Fail closed under contention/database errors. */
    private function reserve_quota($bucket, $limit, $seconds) {
        global $wpdb;
        $key = 'm2labs_brokenlinks_quota_' . sanitize_key($bucket);
        $now = time();
        for ($attempt=0; $attempt<5; $attempt++) {
            $previous = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $key));
            if (null === $previous) {
                $inserted = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,%s)", $key, $now . ':1', 'off'));
                if (1 === $inserted) { wp_cache_delete($key, 'options'); wp_cache_delete('notoptions', 'options'); return true; }
                if (false === $inserted) return false;
                continue;
            }
            $parts = explode(':', $previous, 2);
            $start = (int) $parts[0]; $count = isset($parts[1]) ? (int)$parts[1] : 0;
            if ($start > $now || $now-$start >= $seconds) { $start=$now; $count=0; }
            if ($count >= $limit) return false;
            $next = $start . ':' . ($count+1);
            $updated = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND option_value=%s", $next, $key, $previous));
            if (1 === $updated) { wp_cache_delete($key, 'options'); return true; }
            if (false === $updated) return false;
        }
        return false;
    }

    public function handle_redirects(){ if(is_admin()||wp_doing_ajax()||wp_doing_cron())return; global $wpdb; $path=$this->current_path(); if ($path==='') return; $bid=get_current_blog_id(); $r=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::redirects_table().' WHERE blog_id=%d AND source_path=%s AND enabled=1 LIMIT 1',$bid,$path)); if($r){ $wpdb->query($wpdb->prepare('UPDATE '.self::redirects_table().' SET hits=hits+1, last_hit=%s, updated_at=%s WHERE id=%d',current_time('mysql'),current_time('mysql'),$r->id)); $target=$r->target_url; if(strpos($target,'/')===0)$target=home_url($target); if(untrailingslashit($target)===untrailingslashit(home_url($path)))return; wp_redirect($target,in_array((int)$r->redirect_code,[301,302,307],true)?(int)$r->redirect_code:301,'M2Labs BrokenLinks'); exit; }
        $settings=self::settings(); if(is_404() && !empty($settings['fallback_enabled']) && !empty($settings['fallback_target'])){ $target=esc_url_raw($settings['fallback_target']); if($target && untrailingslashit($target)!==untrailingslashit(home_url($path))){ wp_redirect($target,in_array((int)($settings['fallback_code']??301),[301,302,307],true)?(int)$settings['fallback_code']:301,'M2Labs BrokenLinks Fallback'); exit; } } if(!empty($settings['auto_redirect']) && is_404()){ $suggest=$this->suggest(home_url($path)); if($suggest && untrailingslashit($suggest)!==untrailingslashit(home_url($path))){ wp_redirect($suggest,301,'M2Labs BrokenLinks Auto'); exit; } }
    }
    public function log_404(){
        if (!is_404() || is_admin() || wp_doing_ajax() || wp_doing_cron()) return;
        $path=$this->current_path();
        if ($path==='') return;
        // Bound all 404 write work, including repeated URLs: 120 writes/minute and 1000/hour per site.
        if (!$this->reserve_quota('log_minute',120,MINUTE_IN_SECONDS) || !$this->reserve_quota('log_hour',1000,HOUR_IN_SECONDS)) return;
        global $wpdb;
        $bid=get_current_blog_id();
        $ref=isset($_SERVER['HTTP_REFERER']) && is_string($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER']),['http','https']) : '';
        $ua=isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])),0,1000) : '';
        $ip=$this->client_ip();
        $hash=$ip!=='' ? hash_hmac('sha256',$ip,wp_salt('auth')) : '';
        $now=current_time('mysql'); $t=self::logs_table();
        // Fixed site row cap bounds storage even when an attacker rotates URLs for days.
        $existing=$wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE blog_id=%d AND request_path=%s",$bid,$path));
        if (!$existing) {
            $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE blog_id=%d AND last_seen < %s LIMIT 1000",$bid,gmdate('Y-m-d H:i:s',current_time('timestamp')-30*DAY_IN_SECONDS)));
            $count=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE blog_id=%d",$bid));
            if ($count>=5000) return;
        }
        if ($existing) $wpdb->query($wpdb->prepare("UPDATE $t SET hits=hits+1,last_seen=%s,referrer=%s,user_agent=%s,ip_hash=%s WHERE id=%d",$now,$ref,$ua,$hash,$existing));
        else $wpdb->insert($t,['blog_id'=>$bid,'request_path'=>$path,'referrer'=>$ref,'user_agent'=>$ua,'ip_hash'=>$hash,'hits'=>1,'first_seen'=>$now,'last_seen'=>$now]);
        $this->maybe_alert_404($path,$ref);
    }

    private function maybe_alert_404($path,$ref){
        $s=self::settings();
        if (empty($s['email_alerts'])) return;
        $to=!empty($s['alert_email']) ? sanitize_email($s['alert_email']) : sanitize_email(get_option('admin_email'));
        if (!is_email($to)) return;
        // A bounded map replaces one transient per URL; it cannot grow with attacker-supplied paths.
        $key='m2labs_brokenlinks_recent_alerts';
        $recent=get_option($key,[]); if (!is_array($recent)) $recent=[];
        $cutoff=time()-DAY_IN_SECONDS;
        $recent=array_filter($recent,static function($sent) use ($cutoff){ return is_int($sent) && $sent>$cutoff; });
        $hash=hash('sha256',$path);
        if (isset($recent[$hash])) return;
        // Reserve before sending: failed transports also consume the budget.
        if (!$this->reserve_quota('mail_interval',1,5*MINUTE_IN_SECONDS) || !$this->reserve_quota('mail_day',10,DAY_IN_SECONDS)) return;
        $recent[$hash]=time();
        update_option($key,array_slice($recent,-10,null,true),false);
        wp_mail($to,'[BrokenLinks] 404 detected: '.$path,"A 404 was detected on ".home_url($path)."\nReferrer: ".$ref."\nSite: ".home_url('/'));
    }

    /** Prefix every spreadsheet-formula-like cell; apply to every CSV and XLS export. */
    private static function spreadsheet_cell($value) {
        $value=(string)$value;
        $probe = ltrim(str_replace("\xEF\xBB\xBF", '', $value), "\x00..\x20\x7f");
        if (preg_match('/^[=+@-]/', $probe) || preg_match('/^[\t\r\n]/', $value)) return "'".$value;
        return $value;
    }
    private static function csv_row($stream,$row) {
        return fputcsv($stream,array_map([__CLASS__,'spreadsheet_cell'],$row),',','"','');
    }

    private function redirect_admin_url($args=[]){ $base=is_network_admin()?network_admin_url('admin.php?page=micevski-brokenlinks'):admin_url('tools.php?page=micevski-brokenlinks'); return add_query_arg(array_merge(['m2labs_brokenlinks_tab'=>'redirects'],$args),$base); }
    private function detected_redirects(){ global $wpdb; $t=self::table(); $bid=is_network_admin()?0:get_current_blog_id(); $where="status='redirect' AND ".$this->scope_condition(); if($bid)$where.=$wpdb->prepare(' AND blog_id=%d',$bid); return $wpdb->get_results("SELECT blog_id,link_url,final_url,http_code,COUNT(*) sources,MAX(checked_at) checked_at FROM $t WHERE $where GROUP BY blog_id,link_url,final_url,http_code ORDER BY sources DESC, link_url ASC"); }
    private function legacy_404to301_rows(){
        global $wpdb; $out=[]; $sites=$this->sites();
        foreach($sites as $site){
            $bid=(int)$site->blog_id; $this->switch_site($bid); global $wpdb;
            $candidates=[$wpdb->prefix.'404_to_301_redirects',$wpdb->prefix.'404_to_301'];
            foreach($candidates as $table){
                $exists=$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table)); if($exists!==$table) continue;
                $cols=$wpdb->get_col("SHOW COLUMNS FROM `$table`",0); if(!$cols) continue;
                $pick=function($names)use($cols){ foreach($names as $n) if(in_array($n,$cols,true)) return $n; return ''; };
                $source=$pick(['source_url','source','source_path','url','from_url','request_path']);
                $target=$pick(['target_url','destination','destination_url','target','redirect_to','to_url','redirect']);
                if(!$source||!$target) continue;
                $id=$pick(['id','ID']); $code=$pick(['redirect_code','status_code','code','type']); $enabled=$pick(['enabled','active','status']);
                $hits=$pick(['hits','hit_count','count']); $last=$pick(['last_hit','last_accessed','updated_at','modified_at']);
                $select=[]; foreach([$id,$source,$target,$code,$enabled,$hits,$last] as $c) if($c && !in_array($c,$select,true)) $select[]=$c;
                $rows=$wpdb->get_results('SELECT `'.implode('`,`',$select).'` FROM `'.$table.'` LIMIT 5000',ARRAY_A);
                foreach($rows as $r){
                    $src=(string)($r[$source]??''); $dst=(string)($r[$target]??''); if($src===''||$dst==='') continue;
                    $rc=$code?(int)preg_replace('/\D+/','',(string)($r[$code]??301)):301; if(!in_array($rc,[301,302,307],true))$rc=301;
                    $en=1; if($enabled){ $v=strtolower((string)($r[$enabled]??'1')); $en=in_array($v,['0','inactive','disabled','off','false'],true)?0:1; }
                    $out[]=(object)['blog_id'=>$bid,'legacy_id'=>$id?(string)($r[$id]??''):'','source'=>$src,'target'=>$dst,'code'=>$rc,'enabled'=>$en,'hits'=>$hits?(int)($r[$hits]??0):0,'last_hit'=>$last?(string)($r[$last]??''):'','provider'=>'404 to 301','table'=>$table];
                }
            }
            $this->restore_site();
        }
        return $out;
    }
    private function legacy_404to301_settings(){
        $out=[];
        foreach($this->sites() as $site){
            $bid=(int)$site->blog_id; $this->switch_site($bid);
            $s=get_option('404_to_301_settings',null);
            $active=is_plugin_active('404-to-301/404-to-301.php') || is_plugin_active_for_network('404-to-301/404-to-301.php');
            if(is_array($s)){
                $enabled=!empty($s['redirect_enabled']); $type=(int)($s['redirect_type']??301);
                $kind=sanitize_key($s['redirect_target']??'none'); $target='';
                if($kind==='link') $target=esc_url_raw($s['redirect_link']??'');
                elseif($kind==='page' && !empty($s['redirect_page'])) $target=get_permalink((int)$s['redirect_page'])?:'';
                $out[$bid]=['found'=>true,'active'=>$active,'enabled'=>$enabled,'code'=>in_array($type,[301,302,307],true)?$type:301,'target'=>$target,'target_type'=>$kind,'version'=>(string)($s['plugin_version']??'')];
            } else {
                $legacy=get_option('i4t3_gnrl_options',null);
                $out[$bid]=['found'=>($legacy!==null),'active'=>$active,'enabled'=>false,'code'=>301,'target'=>'','target_type'=>'unknown','version'=>'legacy'];
            }
            $this->restore_site();
        }
        return $out;
    }
    public function import_legacy_fallback(){
        $this->require_admin('m2labs_brokenlinks_import_legacy_fallback');
        $bid=absint($_GET['blog_id']??get_current_blog_id()); if (!$this->can_manage_site($bid)) wp_die('Permission denied'); $all=$this->legacy_404to301_settings(); $l=$all[$bid]??null;
        if(!$l || empty($l['enabled']) || empty($l['target'])) wp_die('No enabled legacy global fallback with a valid destination was detected.');
        $this->switch_site($bid); $s=self::settings(); $s['fallback_enabled']=1; $s['fallback_target']=esc_url_raw($l['target']); $s['fallback_code']=(int)$l['code']; update_option('m2labs_brokenlinks_redirect_settings',$s); $this->restore_site();
        wp_safe_redirect($this->redirect_admin_url(['fallback_imported'=>1])); exit;
    }
    private function is_soft404_target($url){ $p=strtolower((string)wp_parse_url($url,PHP_URL_PATH)); return strpos($p,'/stranica-nije-pronadjena')!==false || strpos($p,'/404')===0; }
    public function redirects_page(){ global $wpdb; $t=self::redirects_table(); $bid=is_network_admin()?0:get_current_blog_id(); $where='WHERE '.$this->scope_condition(); $rows=$wpdb->get_results("SELECT * FROM $t $where ORDER BY enabled DESC,id DESC LIMIT 2000"); $detected=$this->detected_redirects(); $legacy=$this->legacy_404to301_rows(); $legacy_settings=$this->legacy_404to301_settings(); $edit=isset($_GET['edit_redirect'])?absint($_GET['edit_redirect']):0; $er=$edit?$wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id=%d",$edit)):null; if ($er && !$this->can_manage_site((int)$er->blog_id)) wp_die('Permission denied'); $soft_count=0; foreach($detected as $d)if($this->is_soft404_target($d->final_url))$soft_count++; ?>
      <div class="m2labs-bl-redirect-summary"><div><strong><?php echo count($rows);?></strong><span>Managed redirects</span></div><div><strong><?php echo count($legacy);?></strong><span>Legacy rules</span></div><div><strong><?php echo count($detected);?></strong><span>Observed redirects</span></div><div><strong><?php echo $soft_count;?></strong><span>Soft 404</span></div></div>
      <?php if(!empty($_GET['redirect_saved'])):?><div class="notice notice-success is-dismissible"><p><strong>Redirect saved.</strong> The rule is now managed by BrokenLinks.</p></div><?php endif;?>
      <div class="m2labs-bl-panel"><div class="m2labs-bl-panel-head"><div><h2>Redirect Manager</h2><p>Create and manage redirects handled by BrokenLinks.</p></div><a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=m2labs_brokenlinks_export_redirects'),'m2labs_brokenlinks_export_redirects'));?>">Export CSV</a></div>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>" class="m2labs-bl-redirect-form m2labs-bl-modern-form"><?php wp_nonce_field('m2labs_brokenlinks_save_redirect');?><input type="hidden" name="action" value="m2labs_brokenlinks_save_redirect"><input type="hidden" name="id" value="<?php echo $er?(int)$er->id:0;?>"><input type="hidden" name="blog_id" value="<?php echo $er?(int)$er->blog_id:(int)get_current_blog_id();?>">
      <div class="m2labs-bl-field m2labs-bl-field-wide"><label>Source URL</label><input required name="source_path" value="<?php echo esc_attr($er->source_path??'');?>" placeholder="/old-url/"></div>
      <div class="m2labs-bl-field m2labs-bl-field-wide"><label>Destination URL</label><input required name="target_url" value="<?php echo esc_attr($er->target_url??'');?>" placeholder="/new-url/ or https://..."></div>
      <div class="m2labs-bl-field"><label>Redirect type</label><select name="redirect_code"><?php foreach([301=>'301 Permanent',302=>'302 Temporary',307=>'307 Temporary'] as $c=>$label):?><option value="<?php echo $c;?>" <?php selected((int)($er->redirect_code??301),$c);?>><?php echo esc_html($label);?></option><?php endforeach;?></select></div>
      <div class="m2labs-bl-field m2labs-bl-toggle-field"><label>Status</label><label class="m2labs-bl-switch"><input type="checkbox" name="enabled" value="1" <?php checked($er?((int)$er->enabled===1):true);?>><span class="m2labs-bl-slider"></span><em>Enabled</em></label></div>
      <div class="m2labs-bl-form-action"><button class="button button-primary"><?php echo $er?'Save changes':'+ Add redirect';?></button><?php if($er):?><a class="button" href="<?php echo esc_url($this->redirect_admin_url());?>">Cancel</a><?php endif;?></div></form>
      <h3>Managed by BrokenLinks</h3><table class="widefat striped m2labs-bl-table"><thead><tr><th>Status</th><th>Site</th><th>Source</th><th>Target</th><th>Type</th><th>Origin</th><th>Hits / Last hit</th><th>Action</th></tr></thead><tbody><?php if(!$rows):?><tr><td colspan="8">No BrokenLinks-managed redirects yet.</td></tr><?php endif; foreach($rows as $r):?><tr><td><span class="m2labs-bl-status <?php echo $r->enabled?'m2labs-bl-ok':'m2labs-bl-redirect';?>"><?php echo $r->enabled?'ACTIVE':'DISABLED';?></span></td><td><?php echo (int)$r->blog_id;?></td><td><code><?php echo esc_html($r->source_path);?></code></td><td><code><?php echo esc_html($r->target_url);?></code></td><td><?php echo (int)$r->redirect_code;?></td><td><?php echo esc_html($r->origin);?></td><td><?php echo (int)$r->hits;?><br><small><?php echo esc_html($r->last_hit?:'—');?></small></td><td><a class="button button-small" href="<?php echo esc_url($this->redirect_admin_url(['edit_redirect'=>(int)$r->id]));?>">Edit</a> <a class="button button-small" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=m2labs_brokenlinks_toggle_redirect&id='.(int)$r->id),'m2labs_brokenlinks_toggle_redirect'));?>"><?php echo $r->enabled?'Disable':'Enable';?></a> <a class="button button-small" onclick="return confirm('Delete this BrokenLinks redirect?');" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=m2labs_brokenlinks_delete_redirect&id='.(int)$r->id),'m2labs_brokenlinks_delete_redirect'));?>">Delete</a></td></tr><?php endforeach;?></tbody></table></div>
      <div class="m2labs-bl-panel"><h2>Migration from 404 to 301</h2><p>BrokenLinks reads the old plugin without changing it. Import creates a BrokenLinks copy so you can test before deactivating the legacy plugin.</p><?php foreach($legacy_settings as $site_id=>$ls): $this->switch_site((int)$site_id); $ms=self::settings(); $sitename=get_bloginfo('name'); $this->restore_site(); ?><div class="m2labs-bl-migration-card"><div><strong><?php echo esc_html($sitename);?></strong><span class="m2labs-bl-status <?php echo !empty($ls['active'])?'m2labs-bl-ok':'m2labs-bl-redirect';?>"><?php echo !empty($ls['active'])?'LEGACY ACTIVE':'LEGACY INACTIVE';?></span></div><?php if(!empty($ls['found'])):?><div class="m2labs-bl-migration-grid"><span>Global fallback</span><strong><?php echo !empty($ls['enabled'])?'Enabled':'Disabled';?></strong><span>Destination</span><code><?php echo esc_html($ls['target']?:'Not configured / not detected');?></code><span>HTTP type</span><strong><?php echo (int)$ls['code'];?></strong><span>BrokenLinks copy</span><strong><?php echo !empty($ms['fallback_enabled'])?'Ready':'Not imported';?></strong></div><?php if(!empty($ls['enabled'])&&!empty($ls['target'])&&empty($ms['fallback_enabled'])):?><a class="button button-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=m2labs_brokenlinks_import_legacy_fallback&blog_id='.(int)$site_id),'m2labs_brokenlinks_import_legacy_fallback'));?>">Import global fallback</a><?php elseif(!empty($ms['fallback_enabled'])):?><p class="m2labs-bl-ready">✓ Global fallback is configured in BrokenLinks. After testing with the old plugin deactivated, you can retire the legacy plugin.</p><?php endif;?><?php else:?><p>No 404 to 301 settings detected for this site.</p><?php endif;?></div><?php endforeach;?>
      <h3>Stored legacy redirect rules</h3><div class="m2labs-bl-inline-actions"><?php if($legacy):?><a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=m2labs_brokenlinks_export_legacy_redirects'),'m2labs_brokenlinks_export_legacy_redirects'));?>">Backup legacy CSV</a><a class="button button-primary" onclick="return confirm('Copy all detected 404 to 301 rules into BrokenLinks as DISABLED rules?');" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=m2labs_brokenlinks_import_legacy_redirects'),'m2labs_brokenlinks_import_legacy_redirects'));?>">Import legacy rules</a><?php endif;?></div><table class="widefat striped m2labs-bl-table"><thead><tr><th>Site</th><th>Status</th><th>Source</th><th>Destination</th><th>Type</th><th>Hits</th><th>Last hit</th><th>Provider</th></tr></thead><tbody><?php if(!$legacy):?><tr><td colspan="8">No stored custom rules detected. This is normal when the old plugin only uses a global 404 fallback.</td></tr><?php endif; foreach($legacy as $r):?><tr><td><?php echo (int)$r->blog_id;?></td><td><span class="m2labs-bl-status <?php echo $r->enabled?'m2labs-bl-ok':'m2labs-bl-redirect';?>"><?php echo $r->enabled?'ACTIVE':'DISABLED';?></span></td><td><code><?php echo esc_html($r->source);?></code></td><td><code><?php echo esc_html($r->target);?></code></td><td><?php echo (int)$r->code;?></td><td><?php echo (int)$r->hits;?></td><td><small><?php echo esc_html($r->last_hit?:'—');?></small></td><td><?php echo esc_html($r->provider);?></td></tr><?php endforeach;?></tbody></table></div>
      <div class="m2labs-bl-panel"><h2>Observed Redirects</h2><p>Redirects found by the scanner. Soft 404 destinations should be reviewed rather than imported automatically.</p><table class="widefat striped m2labs-bl-table"><thead><tr><th>Site</th><th>Source URL</th><th>Observed target</th><th>Result</th><th>Used in content</th><th>Last scan</th></tr></thead><tbody><?php if(!$detected):?><tr><td colspan="6">No observed redirects in the latest scan.</td></tr><?php endif; foreach($detected as $d): $soft=$this->is_soft404_target($d->final_url);?><tr><td><?php echo (int)$d->blog_id;?></td><td><code><?php echo esc_html($d->link_url);?></code></td><td><code><?php echo esc_html($d->final_url);?></code></td><td><span class="m2labs-bl-status <?php echo $soft?'m2labs-bl-broken':'m2labs-bl-redirect';?>"><?php echo $soft?'SOFT 404':('REDIRECT '.(int)$d->http_code);?></span></td><td><?php echo (int)$d->sources;?></td><td><?php echo esc_html($d->checked_at);?></td></tr><?php endforeach;?></tbody></table></div><?php }
    public function import_legacy_redirects(){ $this->require_admin('m2labs_brokenlinks_import_legacy_redirects'); global $wpdb; $t=self::redirects_table(); $n=0; foreach($this->legacy_404to301_rows() as $r){ if (!$this->can_manage_site((int)$r->blog_id)) continue; $source=(string)$r->source; $path=wp_parse_url($source,PHP_URL_PATH); if(!$path)$path=$source; $path='/'.ltrim($path,'/'); $exists=$wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE blog_id=%d AND source_path=%s",$r->blog_id,$path)); if($exists)continue; $target=(string)$r->target; $this->switch_site((int)$r->blog_id); $home=home_url('/'); $this->restore_site(); if(strpos($target,$home)===0)$target='/'.ltrim((string)wp_parse_url($target,PHP_URL_PATH),'/'); $now=current_time('mysql'); $wpdb->insert($t,['blog_id'=>(int)$r->blog_id,'source_path'=>$path,'target_url'=>$target,'redirect_code'=>(int)$r->code,'hits'=>(int)$r->hits,'enabled'=>0,'origin'=>'legacy-404-to-301','last_hit'=>$r->last_hit?:null,'created_at'=>$now,'updated_at'=>$now]); $n++; } wp_safe_redirect($this->redirect_admin_url(['legacy_imported'=>$n])); exit; }
    public function export_legacy_redirects(){ $this->require_admin('m2labs_brokenlinks_export_legacy_redirects'); $rows=$this->legacy_404to301_rows(); nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="micevski-brokenlinks-legacy-404-to-301-'.date('Y-m-d-His').'.csv"'); $o=fopen('php://output','w'); fwrite($o,"\xEF\xBB\xBF"); self::csv_row($o,['Site ID','Source','Target','Type','Enabled','Hits','Last hit','Provider','Table']); foreach($rows as $r)self::csv_row($o,[$r->blog_id,$r->source,$r->target,$r->code,$r->enabled,$r->hits,$r->last_hit,$r->provider,$r->table]); fclose($o); exit; }
    public function logs_page(){ global $wpdb; $t=self::logs_table(); $bid=is_network_admin()?0:get_current_blog_id(); $where='WHERE '.$this->scope_condition(); $rows=$wpdb->get_results("SELECT * FROM $t $where ORDER BY last_seen DESC LIMIT 1000"); ?><div class="m2labs-bl-panel m2labs-bl-404-panel"><h2>404 Monitor</h2><p>Sampled frontend 404 requests, grouped by URL. Per site: up to 120 writes per minute, 1000 per hour and 5000 stored URLs. Old entries are pruned after 30 days when new URLs are logged; counts may be incomplete under load.</p><p><a class="button" onclick="return confirm('Clear 404 logs?')" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=m2labs_brokenlinks_clear_404'),'m2labs_brokenlinks_clear_404'));?>">Clear 404 logs</a></p><div class="m2labs-bl-404-scroll" role="region" aria-label="404 request logs" tabindex="0"><table class="widefat striped m2labs-bl-table m2labs-bl-404-table"><colgroup><col class="m2labs-bl-404-url"><col class="m2labs-bl-404-hits"><col class="m2labs-bl-404-referrer"><col class="m2labs-bl-404-agent"><col class="m2labs-bl-404-dates"></colgroup><thead><tr><th>404 URL</th><th>Hits</th><th>Referrer</th><th>User agent</th><th>First / Last seen</th></tr></thead><tbody><?php if(!$rows):?><tr><td colspan="5">No 404 requests logged yet.</td></tr><?php endif; foreach($rows as $r):?><tr><td><code><?php echo esc_html($r->request_path);?></code></td><td><?php echo (int)$r->hits;?></td><td><?php echo $r->referrer?'<a target="_blank" href="'.esc_url($r->referrer).'">'.esc_html($r->referrer).'</a>':'—';?></td><td><small title="<?php echo esc_attr($r->user_agent);?>"><?php echo esc_html(wp_trim_words($r->user_agent,12));?></small></td><td><small><?php echo esc_html($r->first_seen);?><br><?php echo esc_html($r->last_seen);?></small></td></tr><?php endforeach;?></tbody></table></div></div><?php }
    public function settings_page(){ $s=self::settings(); ?><div class="m2labs-bl-panel"><h2>Redirect & 404 Settings</h2><form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>"><?php wp_nonce_field('m2labs_brokenlinks_redirect_settings');?><input type="hidden" name="action" value="m2labs_brokenlinks_save_redirect_settings"><table class="form-table"><tr><th>Automatic 404 redirection</th><td><label><input type="checkbox" name="auto_redirect" value="1" <?php checked(!empty($s['auto_redirect']));?>> Automatically redirect a 404 only when the plugin finds a sufficiently similar published internal URL.</label><p class="description"><strong>Default: OFF.</strong> Manual redirects are safer for SEO.</p></td></tr><tr><th>Email alerts</th><td><label><input type="checkbox" name="email_alerts" value="1" <?php checked(!empty($s['email_alerts']));?>> Send 404 alerts: once per URL per 24 hours, at least 5 minutes apart and at most 10 attempts per 24 hours per site. Failed sends count toward the limit.</label></td></tr><tr><th>Alert email</th><td><input type="email" class="regular-text" name="alert_email" value="<?php echo esc_attr($s['alert_email']??get_option('admin_email'));?>"></td></tr></table><?php submit_button('Save settings');?></form></div><?php }
    public function save_redirect(){
        $this->require_admin('m2labs_brokenlinks_save_redirect');
        global $wpdb;
        // Keep the redirect table healthy even after upgrades where activation hooks were skipped.
        self::create_redirect_tables();
        $t=self::redirects_table();
        $id=absint($_POST['id']??0);
        $raw_source=trim(isset($_POST['source_path']) && is_string($_POST['source_path']) ? wp_unslash($_POST['source_path']) : '');
        $raw_target=trim(isset($_POST['target_url']) && is_string($_POST['target_url']) ? wp_unslash($_POST['target_url']) : '');
        $code=absint($_POST['redirect_code']??301);
        $bid=absint($_POST['blog_id']??get_current_blog_id());
        $enabled=!empty($_POST['enabled'])?1:0;
        if(!$this->can_manage_site($bid)) wp_die('Permission denied');
        if($id){
            $owner=$wpdb->get_var($wpdb->prepare("SELECT blog_id FROM $t WHERE id=%d",$id));
            if(!$owner || !$this->can_manage_site((int)$owner)) wp_die('Permission denied');
        }

        // Accept either /relative-path/ or a full URL for Source, but store a local path.
        if(preg_match('#^https?://#i',$raw_source)){
            $source_host=wp_parse_url($raw_source,PHP_URL_HOST);
            $this->switch_site($bid); $site_host=wp_parse_url(home_url('/'),PHP_URL_HOST); $this->restore_site();
            if(!$source_host || strcasecmp((string)$source_host,(string)$site_host)!==0) wp_die('Source URL must belong to this WordPress site.');
            $raw_source=(string)(wp_parse_url($raw_source,PHP_URL_PATH)?:'/');
        }
        $source='/'.ltrim(sanitize_text_field($raw_source),'/');
        if($source==='/' || $raw_target==='' || !in_array($code,[301,302,307],true)) wp_die('Invalid redirect. Please enter a source path and destination URL.');

        if(strpos($raw_target,'/')===0){ $target='/'.ltrim(sanitize_text_field($raw_target),'/'); }
        else { $target=esc_url_raw($raw_target,['http','https']); if(!$target) wp_die('Invalid destination URL.'); }
        if(untrailingslashit($source)===untrailingslashit($target)) wp_die('Source and destination cannot be the same.');

        $now=current_time('mysql');
        if($id){
            $result=$wpdb->update($t,['blog_id'=>$bid,'source_path'=>$source,'target_url'=>$target,'redirect_code'=>$code,'enabled'=>$enabled,'updated_at'=>$now],['id'=>$id]);
        } else {
            $existing=$wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE blog_id=%d AND source_path=%s LIMIT 1",$bid,$source));
            if($existing){
                $result=$wpdb->update($t,['target_url'=>$target,'redirect_code'=>$code,'enabled'=>$enabled,'origin'=>'managed','updated_at'=>$now],['id'=>(int)$existing]);
                $id=(int)$existing;
            } else {
                $result=$wpdb->insert($t,['blog_id'=>$bid,'source_path'=>$source,'target_url'=>$target,'redirect_code'=>$code,'hits'=>0,'enabled'=>$enabled,'origin'=>'managed','created_at'=>$now,'updated_at'=>$now]);
                $id=(int)$wpdb->insert_id;
            }
        }
        if($result===false || !$id){
            wp_die('BrokenLinks could not save this redirect. Database error: '.esc_html($wpdb->last_error ?: 'unknown database error'));
        }
        wp_safe_redirect($this->redirect_admin_url(['redirect_saved'=>1])); exit;
    }
    public function toggle_redirect(){ $this->require_admin('m2labs_brokenlinks_toggle_redirect'); global $wpdb; $id=absint($_GET['id']??0); $r=$wpdb->get_row($wpdb->prepare('SELECT enabled, blog_id FROM '.self::redirects_table().' WHERE id=%d',$id)); if($r && !$this->can_manage_site((int)$r->blog_id))wp_die('Permission denied'); if($r)$wpdb->update(self::redirects_table(),['enabled'=>$r->enabled?0:1,'updated_at'=>current_time('mysql')],['id'=>$id]); wp_safe_redirect($this->redirect_admin_url()); exit; }
    public function delete_redirect(){ $this->require_admin('m2labs_brokenlinks_delete_redirect'); global $wpdb; $id=absint($_GET['id']??0); $owner=$wpdb->get_var($wpdb->prepare('SELECT blog_id FROM '.self::redirects_table().' WHERE id=%d',$id)); if($owner && !$this->can_manage_site((int)$owner))wp_die('Permission denied'); $wpdb->delete(self::redirects_table(),['id'=>$id]); wp_safe_redirect($this->redirect_admin_url()); exit; }
    public function import_detected_redirects(){ $this->require_admin('m2labs_brokenlinks_import_detected_redirects'); global $wpdb; $t=self::redirects_table(); $n=0; foreach($this->detected_redirects() as $d){ if (!$this->can_manage_site((int)$d->blog_id)) continue; $path=wp_parse_url($d->link_url,PHP_URL_PATH); if(!$path||!$d->final_url)continue; $exists=$wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE blog_id=%d AND source_path=%s",$d->blog_id,$path)); if($exists)continue; $target=$d->final_url; $home=''; $this->switch_site((int)$d->blog_id); $home=home_url('/'); $this->restore_site(); if(strpos($target,$home)===0)$target='/'.ltrim((string)wp_parse_url($target,PHP_URL_PATH),'/'); $now=current_time('mysql'); $wpdb->insert($t,['blog_id'=>(int)$d->blog_id,'source_path'=>'/'.ltrim($path,'/'),'target_url'=>$target,'redirect_code'=>in_array((int)$d->http_code,[301,302,307],true)?(int)$d->http_code:301,'hits'=>0,'enabled'=>0,'origin'=>'detected-import','created_at'=>$now,'updated_at'=>$now]); $n++; } wp_safe_redirect($this->redirect_admin_url(['imported'=>$n])); exit; }
    public function export_redirects(){ $this->require_admin('m2labs_brokenlinks_export_redirects'); global $wpdb; $rows=$wpdb->get_results('SELECT * FROM '.self::redirects_table().(' WHERE '.$this->scope_condition()).' ORDER BY blog_id,source_path'); nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="micevski-brokenlinks-redirects-'.date('Y-m-d-His').'.csv"'); $o=fopen('php://output','w'); fwrite($o,"\xEF\xBB\xBF"); self::csv_row($o,['Site ID','Source','Target','Type','Enabled','Origin','Hits','Last hit','Created','Updated']); foreach($rows as $r)self::csv_row($o,[$r->blog_id,$r->source_path,$r->target_url,$r->redirect_code,$r->enabled,$r->origin,$r->hits,$r->last_hit,$r->created_at,$r->updated_at]); fclose($o); exit; }
    public function clear_404(){ $this->require_admin('m2labs_brokenlinks_clear_404'); global $wpdb; $wpdb->query('DELETE FROM '.self::logs_table().' WHERE '.$this->scope_condition()); wp_safe_redirect(admin_url('tools.php?page=micevski-brokenlinks&m2labs_brokenlinks_tab=404')); exit; }
    public function save_redirect_settings(){ $this->require_admin('m2labs_brokenlinks_redirect_settings'); $old=self::settings(); update_option('m2labs_brokenlinks_redirect_settings',array_merge($old,['auto_redirect'=>!empty($_POST['auto_redirect'])?1:0,'email_alerts'=>!empty($_POST['email_alerts'])?1:0,'alert_email'=>sanitize_email(isset($_POST['alert_email']) && is_string($_POST['alert_email']) ? wp_unslash($_POST['alert_email']) : '')])); wp_safe_redirect(admin_url('tools.php?page=micevski-brokenlinks&m2labs_brokenlinks_tab=settings')); exit; }
    private function export_rows(){ global $wpdb; return $wpdb->get_results('SELECT * FROM '.self::table().(' WHERE '.$this->scope_condition()).' ORDER BY blog_id, status, source_title'); }
    public function export_csv(){ $this->require_admin('m2labs_brokenlinks_export'); $rows=$this->export_rows(); nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="micevski-brokenlinks-'.date('Y-m-d-His').'.csv"'); $o=fopen('php://output','w'); fwrite($o,"\xEF\xBB\xBF"); self::csv_row($o,['Site ID','Source','Source URL','Link','HTTP','Status','Final URL','Suggestion','Anchor','Checked']); foreach($rows as $r)self::csv_row($o,[$r->blog_id,$r->source_title,$r->source_url,$r->link_url,$r->http_code,$r->status,$r->final_url,$r->suggestion,$r->anchor_text,$r->checked_at]); fclose($o); exit; }
    public function export_excel(){ $this->require_admin('m2labs_brokenlinks_export'); $rows=$this->export_rows(); nocache_headers(); header('Content-Type: application/vnd.ms-excel; charset=utf-8'); header('Content-Disposition: attachment; filename="micevski-brokenlinks-'.date('Y-m-d-His').'.xls"'); echo "<table border='1'><tr><th>Site ID</th><th>Source</th><th>Source URL</th><th>Link</th><th>HTTP</th><th>Status</th><th>Final URL</th><th>Suggestion</th><th>Anchor</th><th>Checked</th></tr>"; foreach($rows as $r){echo '<tr>'; foreach([$r->blog_id,$r->source_title,$r->source_url,$r->link_url,$r->http_code,$r->status,$r->final_url,$r->suggestion,$r->anchor_text,$r->checked_at] as $v)echo '<td>'.esc_html(self::spreadsheet_cell($v)).'</td>'; echo '</tr>'; } echo '</table>'; exit; }
}
