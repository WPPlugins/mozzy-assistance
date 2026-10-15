<?php
defined('ABSPATH') || exit;
function mozzy_assistance_restore_wizard_render()
{
    if(!mozzy_assistance_access_allowed('restore'))return;
    // Recovery OAuth redirects return here, rather than to Overview/Backups.
    $notice = get_transient('mozzy_assistance_notice_'.get_current_user_id());
    delete_transient('mozzy_assistance_notice_'.get_current_user_id());
    if (is_array($notice)) {
        if (($notice['type'] ?? '') === 'success') {
            ?><div data-geckada-toast role="status"><?php echo esc_html($notice['message'] ?? ''); ?></div><?php
        } else {
            ?><div class="notice <?php echo ($notice['type'] ?? '') === 'warning' ? 'notice-warning' : 'notice-error'; ?>"><p><?php echo esc_html($notice['message'] ?? ''); ?></p></div><?php
        }
    }
    $job=mozzy_assistance_restore_job();$pending=(array)get_option('mozzy_assistance_restore_request',[]);
    $active=is_array($job)||in_array($pending['state']??'',['awaiting_prebackup','restoring'],true);
    $target=rtrim(home_url('/'),'/');$host=wp_parse_url($target,PHP_URL_HOST);
    ?>
    <?php if (!$active && is_file(mozzy_assistance_restore_directory().'/.restore-site.lock')) { ?><div class="notice notice-error"><p>The restore needs recovery. Visitors remain blocked. Restore a verified backup or the safety backup from Backups.</p></div><?php } ?>
    <section class="mozzy-import-card mozzy-restore-wizard" data-mozzy-import data-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('mozzy_assistance_import')); ?>" data-target="<?php echo esc_attr($target); ?>" data-host="<?php echo esc_attr($host); ?>" data-restoring="<?php echo $active?'yes':'no'; ?>">
        <div class="mozzy-restore-target"><span class="mozzy-restore-target-icon" aria-hidden="true">↺</span><div><span>Restore to this website</span><strong><?php echo esc_html($target); ?></strong></div></div>
        <div class="mozzy-restore-viewport"><div class="mozzy-restore-panels">
            <section class="mozzy-restore-panel is-active" data-panel="start" aria-labelledby="restore-source-title">
                <h2 id="restore-source-title" tabindex="-1">Where is your backup?</h2>
                <div class="mozzy-restore-providers">
                    <?php foreach(['google_drive'=>['Google Drive','google-drive.webp','is-google-drive'],'backblaze_b2'=>['Backblaze B2','backblaze.webp','is-backblaze'],'s3_compatible'=>['Amazon S3','amazon-s3.webp','is-s3']] as $id=>$provider){ ?>
                    <button type="button" data-provider="<?php echo esc_attr($id); ?>" aria-label="<?php echo esc_attr($provider[0]); ?>" aria-pressed="false"><span class="mozzy-assistance-provider-icon" aria-hidden="true"><span class="mozzy-assistance-provider-crop <?php echo esc_attr($provider[2]); ?>"><img src="<?php echo esc_url(MOZZY_ASSISTANCE_URL.'assets/'.$provider[1]); ?>" alt=""></span></span><span class="mozzy-assistance-provider-name"><?php echo esc_html($provider[0]); ?></span></button><?php } ?>
                    <button type="button" data-source-choice="upload"><span class="mozzy-assistance-provider-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6M12 18v-6m-3 3 3-3 3 3"/></svg></span><span class="mozzy-assistance-provider-name">Upload files</span></button>
                </div>
            </section>
            <section class="mozzy-restore-panel" data-panel="remote" aria-hidden="true" inert>
                <div class="mozzy-restore-provider-heading"><h2 data-provider-title tabindex="-1">Backup source</h2><button type="button" class="button button-secondary mozzy-action-neutral mozzy-restore-connect" data-provider-connect><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 4v6h-6M4 20v-6h6"/><path d="M5.5 9a7 7 0 0 1 11.6-4L20 10M4 14l2.9 5A7 7 0 0 0 18.5 15"/></svg><span data-provider-connect-label>Connect</span></button></div>
                <div data-provider-body hidden>
                    <form data-source-settings hidden><p data-source-settings-help></p>
                        <div data-object-settings class="mozzy-restore-settings-grid"><label class="mozzy-assistance-field"><span>Endpoint</span><input name="endpoint" type="url" placeholder="https://s3.region.amazonaws.com"></label><label class="mozzy-assistance-field"><span>Region</span><input name="region"></label><label class="mozzy-assistance-field"><span>Bucket</span><input name="bucket"></label><label class="mozzy-assistance-field"><span>Backup folder (optional)</span><input name="path"></label><label class="mozzy-assistance-field"><span>Access key ID</span><input name="access_key" autocomplete="off"></label></div>
                        <label class="mozzy-assistance-field"><span data-secret-label>Secret key</span><input name="secret" type="password" autocomplete="new-password" placeholder="Leave blank to keep a saved key"></label><button class="button button-secondary" type="submit">Save connection</button>
                    </form>
                    <p data-source-feedback role="status" aria-live="polite"></p>
                    <div data-source-browser hidden><div class="mozzy-restore-browse-heading"><h3>Backup folders</h3><button type="button" class="mozzy-restore-back" data-folders-refresh>Refresh</button></div><div data-source-folders class="mozzy-restore-folder-list"></div>
                        <details class="mozzy-import-accordion"><summary>Use a folder link or path</summary><form data-import-cloud-scan class="mozzy-import-accordion-content"><label class="mozzy-assistance-field"><span>Backup folder</span><input name="folder"></label><button type="submit" class="button button-secondary">Browse folder</button></form></details>
                        <form id="geckada-cloud-backup-pick" data-import-cloud-pick hidden><div class="mozzy-restore-browse-heading"><h3 data-backup-folder-name>Choose a backup</h3><button type="button" class="mozzy-restore-back" data-folders-back>← Folders</button></div><div data-backup-list class="mozzy-restore-backup-list"></div><input type="hidden" name="backup">
                            <div data-cloud-key hidden><label class="mozzy-assistance-field"><span>Recovery key for this encrypted backup</span><input type="file" name="cloud_recovery_key" accept=".json"></label></div>
                            <p class="mozzy-restore-overwrite" data-overwrite-summary hidden></p><label class="mozzy-restore-consent"><input type="checkbox" name="replace_consent" required><span>Replace <strong><?php echo esc_html($host); ?></strong>. Verify the backup and create a local safety backup before restoration.</span></label>
                        </form>
                    </div>
                    <button type="button" class="mozzy-restore-back" data-source-edit>Connection settings</button>
                </div>
                <div class="mozzy-restore-form-actions"><button type="button" class="button button-secondary mozzy-action-neutral" data-back="start">← Backup source</button><button type="submit" form="geckada-cloud-backup-pick" class="button button-primary" data-cloud-restore disabled hidden>Restore backup</button></div>
            </section>
            <section class="mozzy-restore-panel" data-panel="upload" aria-hidden="true" inert>
                <h2 tabindex="-1">Upload your backup</h2><p>Select a complete backup or its manifest and all parts.</p>
                <p data-upload-feedback role="status" aria-live="polite"></p><form data-import-upload><input type="hidden" name="import_mode" value="migrate">
                    <details class="mozzy-import-accordion" open><summary>Complete backup set</summary><div class="mozzy-import-accordion-content"><label class="mozzy-assistance-field"><span>Backup files</span><input type="file" name="backup_set" accept=".zip,.mzb" multiple required></label></div></details>
                    <details class="mozzy-import-accordion"><summary>Recovery key <small>Encrypted backups only</small></summary><div class="mozzy-import-accordion-content"><label class="mozzy-assistance-field"><span>Recovery key JSON</span><input type="file" name="recovery_key" accept=".json"></label></div></details>
                    <label class="mozzy-restore-consent"><input type="checkbox" name="replace_consent" required><span>Replace <strong><?php echo esc_html($host); ?></strong>. Verify the backup and create a local safety backup before restoration.</span></label><div class="mozzy-restore-form-actions"><button type="button" class="button button-secondary mozzy-action-neutral" data-back="start">← Backup source</button><button type="submit" class="button button-primary">Restore backup</button></div>
                </form>
            </section>
            <section class="mozzy-restore-panel" data-panel="progress" aria-hidden="true" inert>
                <p class="mozzy-restore-eyebrow">RESTORE IN PROGRESS</p><h2 data-progress-title tabindex="-1">Preparing your backup</h2><p data-progress-description>Keep this page open while your backup is received, verified and restored.</p>
                <ol class="mozzy-restore-milestones"><li data-milestone="receive">Receive backup</li><li data-milestone="verify">Verify backup</li><li data-milestone="safety">Safety backup</li><li data-milestone="restore">Restore website</li></ol>
                <div data-import-status role="status" aria-live="polite"><p data-import-message></p><div class="mozzy-restore-progress-line"><progress max="100" value="0" data-import-progress aria-label="Restoration progress"></progress><span data-progress-percent>0%</span></div></div>
                <p data-progress-error role="alert" hidden></p><button type="button" class="button button-secondary" data-progress-retry hidden>Resume</button>
                <div data-import-review hidden><h3>Backup verified</h3><dl data-import-summary></dl><form data-import-confirm><label class="mozzy-assistance-field"><span data-import-confirm-label>Type MIGRATE to confirm</span><input name="confirmation" autocomplete="off" required></label><button class="button button-primary" data-import-confirm-button>Replace this website</button></form></div>
                <button class="button button-secondary" type="button" data-import-reset hidden>Start again</button>
                <p data-reconnect-status role="status" hidden></p><a class="button button-secondary" data-reconnect-link hidden href="<?php echo esc_url(admin_url('admin.php?page=geckada')); ?>">Connect to Geckada</a>
                <a class="button button-primary" href="<?php echo esc_url(home_url('/')); ?>" data-restored-site hidden>Open restored website</a>
            </section>
        </div></div>
    </section>
    <?php
}
