<?php
/** Replace this theme after its headers identify a renamed upload package. */
if (!defined('ABSPATH')) {
    exit;
}

class Shiroki_Theme_Overwrite {
    private static $operations = array();

    private $upgrader;
    private $token;
    private $source;
    private $remote;
    private $slug;
    private $local_root;
    private $target;
    private $core_target;
    private $backup;
    private $backup_path;
    private $backup_ready = false;
    private $backup_started = false;
    private $backup_finished = false;
    private $had_theme = false;
    private $install_allowed = false;
    private $committed = false;

    /** Track early validation failures too: the native skin only stores its own result. */
    public static function track_result($source, $remote, $upgrader, $extra) {
        $token = $extra['shiroki_install_operation'] ?? '';
        if (!($upgrader instanceof Theme_Upgrader) || ($extra['type'] ?? '') !== 'theme'
            || ($extra['action'] ?? '') !== 'install' || !is_string($token) || $token === '') {
            return $source;
        }
        $capture = null;
        $capture = static function ($result, $hook_extra) use ($upgrader, $token, &$capture) {
            if (($hook_extra['shiroki_install_operation'] ?? '') === $token) {
                $upgrader->result = $result;
                remove_filter('upgrader_install_package_result', $capture, PHP_INT_MAX);
            }
            return $result;
        };
        add_filter('upgrader_install_package_result', $capture, PHP_INT_MAX, 2);
        return $source;
    }

    /** Called after core has validated the prepared theme package. */
    public static function prepare($source, $remote, $upgrader, $extra) {
        global $wp_filesystem;
        if (is_wp_error($source) || !($upgrader instanceof Theme_Upgrader)
            || ($extra['type'] ?? '') !== 'theme' || ($extra['action'] ?? '') !== 'install'
            || !empty($extra['shiroki_install_target']) || !is_string($source)) {
            return $source;
        }
        $slug = shiroki_theme_directory_slug();
        if (basename(untrailingslashit(wp_normalize_path($source))) !== $slug
            || !shiroki_theme_own_root($source)) {
            return $source;
        }
        $token = $extra['shiroki_install_operation'] ?? '';
        $destination = $extra['shiroki_install_destination'] ?? '';
        $upgrade = trailingslashit($wp_filesystem->wp_content_dir()) . 'upgrade';
        if (!is_string($token) || $token === '' || !is_string($destination) || $destination === ''
            || !shiroki_theme_staging_contains($remote, $upgrade)
            || !shiroki_theme_staging_contains($source, $remote)) {
            return shiroki_theme_prepare_error('overwrite_context');
        }
        foreach (self::$operations as $operation) {
            if ($operation->upgrader === $upgrader || $operation->token === $token) {
                return shiroki_theme_prepare_error('overwrite_pending');
            }
        }
        $operation = new self();
        $operation->upgrader = $upgrader;
        $operation->token = $token;
        $operation->slug = $slug;
        $operation->source = untrailingslashit(wp_normalize_path($source));
        $operation->remote = untrailingslashit(wp_normalize_path($remote));
        $operation->local_root = get_theme_root($slug);
        $installed_root = $wp_filesystem->find_folder($operation->local_root);
        $core_root = $wp_filesystem->find_folder($destination);
        if (!$installed_root || !$core_root) {
            return $operation->abort(shiroki_theme_prepare_error('overwrite_theme_root'));
        }
        $operation->target = untrailingslashit(wp_normalize_path($installed_root)) . '/' . $slug;
        $operation->core_target = untrailingslashit(wp_normalize_path($core_root)) . '/' . $slug;
        $operation->backup = array('slug' => $slug, 'src' => $operation->local_root, 'dir' => 'themes');
        $operation->backup_path = trailingslashit($wp_filesystem->wp_content_dir()) . 'upgrade-temp-backup/themes/' . $slug;
        if ($operation->is_relocated() && $wp_filesystem->exists($operation->core_target)) {
            return $operation->abort(shiroki_theme_prepare_error('overwrite_destination_conflict', '默认主题目录已有同名项目，已中止覆盖安装，现有主题未改动。'));
        }
        if ($wp_filesystem->exists($operation->backup_path)) {
            return $operation->abort(shiroki_theme_prepare_error('overwrite_backup_conflict', '上次主题安装的备份仍然存在，已中止覆盖安装，请先恢复或处理备份。'));
        }
        $operation->had_theme = $wp_filesystem->exists($operation->target);
        if ($operation->had_theme && !shiroki_theme_own_root($operation->target)) {
            return $operation->abort(shiroki_theme_prepare_error('overwrite_target_conflict'));
        }
        self::$operations[$token] = $operation;
        add_filter('upgrader_post_install', array($operation, 'relocate'), 5, 3);
        add_action('upgrader_process_complete', array($operation, 'complete'), PHP_INT_MAX, 2);
        add_action('shutdown', array($operation, 'shutdown'), 10, 0);

        if ($operation->had_theme) {
            $operation->backup_started = true;
            $moved = $upgrader->move_to_temp_backup_dir($operation->backup);
            $operation->backup_finished = true;
            // move_dir() can finish copying but leave a partly deleted original behind.
            // A successful copy is the complete recovery copy even if that deletion failed.
            $operation->backup_ready = $moved === true && $wp_filesystem->is_dir($operation->backup_path);
            if (!$operation->backup_ready || $wp_filesystem->exists($operation->target)) {
                $error = is_wp_error($moved) ? $moved : shiroki_theme_prepare_error('overwrite_backup');
                $upgrader->result = $error;
                $operation->rollback();
                return $error;
            }
        }
        $operation->install_allowed = true;
        return $source;
    }

    private function matches($extra) {
        return is_array($extra) && ($extra['shiroki_install_operation'] ?? '') === $this->token
            && ($extra['type'] ?? '') === 'theme' && ($extra['action'] ?? '') === 'install';
    }

    private function abort($error) {
        $this->upgrader->result = $error;
        $this->cleanup_source();
        return $error;
    }

    private function same_path($left, $right) {
        return untrailingslashit(wp_normalize_path($left)) === untrailingslashit(wp_normalize_path($right));
    }

    private function is_relocated() {
        return !$this->same_path($this->target, $this->core_target);
    }

    private function result_matches($result, $target) {
        return is_array($result) && isset($result['source'], $result['remote_destination'])
            && $this->same_path($result['source'], $this->source)
            && $this->same_path($result['remote_destination'], $target)
            && ($result['destination_name'] ?? '') === $this->slug;
    }

    /** Move a validated default-root installation back to its existing custom root. */
    public function relocate($response, $extra, $result) {
        global $wp_filesystem;
        if (!$this->matches($extra) || is_wp_error($response) || !$this->is_relocated()) {
            return $response;
        }
        if (!$this->result_matches($result, $this->core_target)
            || !$wp_filesystem->is_dir($this->core_target) || $wp_filesystem->exists($this->target)) {
            return shiroki_theme_prepare_error('overwrite_relocate_conflict');
        }
        $moved = move_dir($this->core_target, $this->target);
        if (is_wp_error($moved)) {
            return $moved;
        }
        if ($moved !== true || !$wp_filesystem->is_dir($this->target) || $wp_filesystem->exists($this->core_target)) {
            return shiroki_theme_prepare_error('overwrite_relocate');
        }
        $result['destination'] = trailingslashit($this->local_root) . $this->slug . '/';
        $result['local_destination'] = $this->local_root;
        $result['remote_destination'] = trailingslashit($this->target);
        $this->upgrader->result = $result;
        wp_clean_themes_cache();
        return $response;
    }

    public function complete($upgrader, $extra) {
        global $wp_filesystem;
        if ($upgrader !== $this->upgrader || !$this->matches($extra)) {
            return;
        }
        $result = $upgrader->skin->result;
        if ($this->result_matches($result, $this->target) && shiroki_theme_own_root($this->target)
            && (!$this->is_relocated() || !$wp_filesystem->exists($this->core_target))) {
            $this->committed = true;
            if (function_exists('shiroki_clear_all_cache')) {
                shiroki_clear_all_cache();
            }
            $this->finish_success();
            return;
        }
        $upgrader->result = is_wp_error($result) ? $result : shiroki_theme_prepare_error('overwrite_result');
        $this->rollback();
    }

    public function shutdown() {
        if ($this->committed) {
            $this->finish_success();
        } else {
            $this->rollback();
        }
    }

    private function finish_success() {
        global $wp_filesystem;
        $cleaned = true;
        if ($this->backup_ready && $wp_filesystem->exists($this->backup_path)) {
            $deleted = $this->upgrader->delete_temp_backup(array($this->backup));
            $cleaned = $deleted === true && !$wp_filesystem->exists($this->backup_path);
            if (!$cleaned) {
                error_log('[LoliMeow] 主题已安装，旧主题备份未能清理：' . $this->backup_path);
            }
        }
        if ($this->cleanup_source() && $cleaned) {
            $this->detach();
        }
    }

    /** A failed restore keeps its hooks and backup for a shutdown retry. */
    private function rollback() {
        global $wp_filesystem;
        $restored = true;
        if ($this->install_allowed && $this->is_relocated() && $wp_filesystem->exists($this->core_target)) {
            $restored = $wp_filesystem->delete($this->core_target, true);
        }
        if (!$this->backup_ready && $this->backup_started && $wp_filesystem->is_dir($this->backup_path)) {
            if (!$wp_filesystem->exists($this->target)) {
                $this->backup_ready = true;
            } elseif (!$this->backup_finished) {
                // A fatal interrupted the backup itself; preserve both copies rather than guess which is complete.
                $restored = false;
            } elseif (!$this->install_allowed) {
                // A failed copy leaves the original intact; never restore an incomplete backup over it.
                $restored = $wp_filesystem->delete($this->backup_path, true) && $restored;
            }
        }
        if ($this->backup_ready) {
            $result = $this->upgrader->restore_temp_backup(array($this->backup));
            $restored = $result === true && $wp_filesystem->is_dir($this->target)
                && !$wp_filesystem->exists($this->backup_path) && $restored;
        } elseif ($this->install_allowed && !$this->had_theme && $wp_filesystem->exists($this->target)) {
            $restored = $wp_filesystem->delete($this->target, true) && $restored;
        }
        $cleaned = $this->cleanup_source();
        if ($restored && $cleaned) {
            $this->detach();
            wp_clean_themes_cache();
        } elseif (!$restored) {
            error_log('[LoliMeow] 主题安装失败，自动恢复未完成，请保留并检查备份：' . $this->backup_path);
        }
    }

    private function cleanup_source() {
        global $wp_filesystem;
        $upgrade = trailingslashit($wp_filesystem->wp_content_dir()) . 'upgrade';
        if (!shiroki_theme_staging_contains($this->remote, $upgrade)) {
            return false;
        }
        if ($wp_filesystem->exists($this->remote) && !$wp_filesystem->delete($this->remote, true)) {
            error_log('[LoliMeow] 主题安装临时目录未能清理：' . $this->remote);
            return false;
        }
        return true;
    }

    private function detach() {
        remove_filter('upgrader_post_install', array($this, 'relocate'), 5);
        remove_action('upgrader_process_complete', array($this, 'complete'), PHP_INT_MAX);
        remove_action('shutdown', array($this, 'shutdown'), 10);
        unset(self::$operations[$this->token]);
    }
}
