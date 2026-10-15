(function () {
    'use strict';
    var card = document.querySelector('[data-mozzy-import]');
    if (!card) return;
    var panels = Array.from(card.querySelectorAll('[data-panel]')), currentPanel = 'start';
    var progressToken = '';
    var googleFolder='', googleName='My Drive', folderTrail=[], provider = '', providerInfo = null, backups = [], session = null, busy = false, restoring = false;
    var upload = card.querySelector('[data-import-upload]'), pick = card.querySelector('[data-import-cloud-pick]');
    var settings = card.querySelector('[data-source-settings]'), browser = card.querySelector('[data-source-browser]');
    var message = card.querySelector('[data-import-message]'), progress = card.querySelector('[data-import-progress]');
    var feedback = card.querySelector('[data-source-feedback]'), errorBox = card.querySelector('[data-progress-error]');
    var reset = card.querySelector('[data-import-reset]'), retry = card.querySelector('[data-progress-retry]');
    var storageKey = 'geckada-import:' + location.origin + location.pathname;
    var names = {google_drive:'Google Drive', backblaze_b2:'Backblaze B2', s3_compatible:'Amazon S3'};
    function remember(value) { try { if (value) sessionStorage.setItem(storageKey,value); else sessionStorage.removeItem(storageKey); } catch (error) {} }
    function resize() { card.querySelector('[data-cloud-restore]').hidden = pick.hidden; var panel = card.querySelector('[data-panel="' + currentPanel + '"]'); // scrollHeight rounds fractional CSS pixels down, clipping the last border.
        card.querySelector('.mozzy-restore-viewport').style.height = Math.ceil(Math.max(panel.scrollHeight, panel.getBoundingClientRect().height)) + 'px'; }
    function reveal(name) {
        var oldIndex = panels.findIndex(function (panel) { return panel.dataset.panel === currentPanel; });
        var nextIndex = panels.findIndex(function (panel) { return panel.dataset.panel === name; });
        currentPanel = name;
        panels.forEach(function (panel,index) {
            var active = index === nextIndex;
            panel.classList.toggle('is-active',active); panel.classList.toggle('is-left',index < nextIndex);
            panel.inert = !active; panel.setAttribute('aria-hidden', active ? 'false' : 'true');
        });
        resize();
        if (oldIndex !== nextIndex) { var title = panels[nextIndex].querySelector('h2'); if (title) title.focus({preventScroll:true}); }
    }
    new ResizeObserver(resize).observe(card.querySelector('.mozzy-restore-panels'));
    panels.forEach(function (panel) { new ResizeObserver(function () { if (panel.dataset.panel === currentPanel) resize(); }).observe(panel); });
    function toggleBusy(value) { busy=value; card.setAttribute('aria-busy',value?'true':'false'); card.querySelectorAll('button,input,select').forEach(function (control) { control.disabled=value; }); if(!value && !pick.elements.backup.value)card.querySelector('[data-cloud-restore]').disabled=true; }
    async function request(operation,fields) {
        var body=new FormData(); body.append('action',operation==='restore_status'&&progressToken?'mozzy_assistance_restore_progress':'mozzy_assistance_import');if(operation==='restore_status'&&progressToken)body.append('progress_token',progressToken); body.append('nonce',card.dataset.nonce);body.append('operation',operation);if(session)body.append('session',session);
        Object.keys(fields||{}).forEach(function(key){body.append(key,fields[key]);});
        var response=await fetch(card.dataset.url,{method:'POST',credentials:'same-origin',body:body,signal:AbortSignal.timeout(120000)});
        var result;try{result=await response.json();}catch(error){throw new Error('The server response was interrupted. Resume to retry from the last saved point.');}
        if(!response.ok||!result.success)throw new Error(result.data && result.data.message || 'This request could not finish. Try again.');return result.data;
    }
    function milestone(active) { var reached=false;card.querySelectorAll('[data-milestone]').forEach(function(item){item.classList.toggle('is-complete',!reached && item.dataset.milestone!==active);item.classList.toggle('is-current',item.dataset.milestone===active);if(item.dataset.milestone===active)reached=true;}); }
    function show(text,percent,phase) {
        message.textContent=text;progress.value=Math.max(0,Math.min(100,percent||0));card.querySelector('[data-progress-percent]').textContent=Math.round(progress.value)+'%';
        if(phase)milestone(phase);resize();
    }
    function fail(error) { if(currentPanel==='progress'){errorBox.hidden=false;errorBox.textContent=error.message;retry.hidden=false;reset.hidden=restoring;card.querySelector('[data-progress-title]').textContent='Restore paused';}else feedback.textContent=error.message;resize(); }
    card.querySelectorAll('[data-source-choice]').forEach(function(button){button.addEventListener('click',function(){reveal(button.dataset.sourceChoice);});});
    card.querySelectorAll('[data-back]').forEach(function(button){button.addEventListener('click',function(){if(!busy)reveal(button.dataset.back);});});
    function connectionSettings(info) {
        settings.querySelector('[data-object-settings]').hidden=provider==='google_drive';
        Object.keys(info.fields||{}).forEach(function(key){if(settings.elements[key])settings.elements[key].value=info.fields[key];});settings.elements.secret.value='';
        settings.querySelector('[data-source-settings-help]').textContent='Enter your backup bucket credentials.';
    }
    async function selectProvider(value) {
        provider=value;googleFolder='';googleName='My Drive';folderTrail=[];reveal('remote');feedback.textContent='';settings.hidden=true;browser.hidden=true;pick.hidden=true;
        card.querySelectorAll('[data-provider]').forEach(function(button){button.setAttribute('aria-pressed',button.dataset.provider===value?'true':'false');});
        card.querySelector('[data-source-edit]').hidden=value==='google_drive';card.querySelector('[data-provider-body]').hidden=false;card.querySelector('[data-provider-title]').textContent=names[value];
        toggleBusy(true);
        try {
            providerInfo=await request('provider_info',{provider:value});connectionSettings(providerInfo);
            card.querySelector('[data-provider-connect-label]').textContent=providerInfo.connected?'Reconnect':'Connect';
            if(providerInfo.connected)await folders();
        }catch(error){fail(error);}finally{toggleBusy(false);resize();}
    }
    card.querySelectorAll('[data-provider]').forEach(function(button){button.addEventListener('click',function(){selectProvider(button.dataset.provider);});});
    async function folders() {
        feedback.textContent='Browsing backup folders…';browser.hidden=false;pick.hidden=true;browser.querySelector('.mozzy-restore-browse-heading h3').textContent=provider==='google_drive'&&googleFolder?googleName:'Backup folders';
        var result=await request('source_folders',{provider:provider,prefix:provider==='google_drive'?googleFolder:(providerInfo.folder||'')});
        var list=card.querySelector('[data-source-folders]');list.replaceChildren();list.hidden=false;pick.elements.backup.value='';
        function folderButton(id,name,callback) { var button=document.createElement('button');button.type='button';button.className='mozzy-restore-folder';var icon=document.createElement('span');icon.textContent='▱';icon.setAttribute('aria-hidden','true');var title=document.createElement('strong');title.textContent=name;var arrow=document.createElement('span');arrow.textContent='→';button.append(icon,title,arrow);button.addEventListener('click',callback||function(){if(provider==='google_drive')googleBrowse(id,name,true);else scan(id,name);});list.append(button); }
        if(provider==='google_drive'&&folderTrail.length)folderButton('', '← Parent folder',function(){var parent=folderTrail.pop();googleBrowse(parent.id,parent.name,false);});
        result.folders.forEach(function(folder){folderButton(folder.id,folder.name);});
        if(provider!=='google_drive')folderButton(result.current||'', 'Browse this bucket folder');
        else if(!googleFolder)folderButton('root','Backups in My Drive',function(){scan('root','My Drive');});
        feedback.textContent=result.folders.length?'':'No folders found. Enter a folder link or path.';resize();
    }
    async function googleBrowse(id,name,rememberParent){if(rememberParent)folderTrail.push({id:googleFolder,name:googleName});googleFolder=id;googleName=name;toggleBusy(true);try{await folders();if(id)await scan(id,name);}catch(error){fail(error);}finally{toggleBusy(false);resize();}}
    card.querySelector('[data-folders-refresh]').addEventListener('click',async function(){toggleBusy(true);try{await folders();}catch(error){fail(error);}finally{toggleBusy(false);}});
    card.querySelector('[data-folders-back]').addEventListener('click',function(){pick.hidden=true;card.querySelector('[data-source-folders]').hidden=false;resize();});
    async function scan(folder,name) {
        toggleBusy(true);feedback.textContent='Checking backup sets in '+(name||folder)+'…';
        try {
            var result=await request('cloud_catalog',{provider:provider,folder:folder});backups=result.backups;
            var list=card.querySelector('[data-backup-list]');list.replaceChildren();pick.elements.backup.value='';
            card.querySelector('[data-backup-folder-name]').textContent=result.name;card.querySelector('[data-source-folders]').hidden=backups.length>0;pick.hidden=!backups.length;
            backups.forEach(function(backup){var label=document.createElement('label');label.className='mozzy-restore-backup';var radio=document.createElement('input');radio.type='radio';radio.name='backup_choice';radio.value=backup.id;var body=document.createElement('span');var title=document.createElement('strong');title.textContent=(backup.source||'Website backup')+' · '+backup.label;var detail=document.createElement('small');detail.textContent=backup.size+' · '+backup.parts+' parts'+(backup.encrypted?' · Encrypted':'');body.append(title,detail);label.append(radio,body);list.append(label);radio.addEventListener('change',function(){pick.elements.backup.value=backup.id;card.querySelector('[data-cloud-key]').hidden=!backup.encrypted;pick.elements.cloud_recovery_key.required=backup.encrypted;var summary=card.querySelector('[data-overwrite-summary]');summary.hidden=false;summary.textContent='Restore '+title.textContent+' to '+card.dataset.host+'.';card.querySelector('[data-cloud-restore]').disabled=false;card.querySelector('[data-cloud-restore]').textContent='Restore backup';resize();});});
            feedback.textContent=backups.length?'':'No complete backup sets found in this folder.';
        }catch(error){fail(error);}finally{toggleBusy(false);resize();}
    }
    card.querySelector('[data-import-cloud-scan]').addEventListener('submit',function(event){event.preventDefault();scan(event.target.elements.folder.value.trim());});
    card.querySelector('[data-source-edit]').addEventListener('click',function(){settings.hidden=!settings.hidden;resize();});
    settings.addEventListener('submit',async function(event){event.preventDefault();toggleBusy(true);var fields={provider:provider};Array.from(settings.elements).forEach(function(input){if(input.name)fields['settings['+input.name+']']=input.value;});try{providerInfo=await request('source_save',fields);settings.hidden=true;feedback.textContent='Connected. Browsing backup folders…';await selectProvider(provider);if(provider==='google_drive'){feedback.textContent='Settings saved. Select Connect to authorize Google Drive.';}}catch(error){fail(error);}finally{toggleBusy(false);resize();}});
    card.querySelector('[data-provider-connect]').addEventListener('click',function(){
        if(provider!=='google_drive'){settings.hidden=false;resize();settings.querySelector('input').focus();return;}
        var popup=window.open(providerInfo.connect_url,'geckada-restore-sign-in','popup,width=580,height=760');
        if(!popup){feedback.textContent='Allow the sign-in popup to connect Google Drive. This page stays open.';return;}
        feedback.textContent='Finish Google sign-in in the connection window.';var selected=provider,previousVersion=providerInfo.connection_version,attempts=0;
        var checking=false;var timer=setInterval(async function(){if(selected!==provider||++attempts>300){clearInterval(timer);window.removeEventListener('message',connected);if(selected===provider){feedback.textContent='Sign-in timed out. Select Reconnect to try again.';resize();}return;}if(checking)return;checking=true;try{var info=await request('provider_info',{provider:selected});if(info.connected&&info.connection_version!==previousVersion){clearInterval(timer);window.removeEventListener('message',connected);await selectProvider(selected);}}catch(error){clearInterval(timer);window.removeEventListener('message',connected);feedback.textContent=error.message;}finally{checking=false;}},2000);
        function connected(event){if(event.origin!==location.origin||event.source!==popup||!event.data||!['geckada-provider-connected','geckada-provider-error'].includes(event.data.type))return;window.removeEventListener('message',connected);clearInterval(timer);if(event.data.type==='geckada-provider-error'){feedback.textContent=event.data.message;resize();return;}selectProvider(selected);}
        window.addEventListener('message',connected);
    });
    async function recoveryKey(input) { var file=input.files[0];if(file&&file.size>16384)throw new Error('The recovery key must be smaller than 16 KB.');return file?await file.text():''; }
    function begin() { errorBox.hidden=true;retry.hidden=true;reset.hidden=true;reveal('progress');toggleBusy(true);card.querySelector('[data-progress-title]').textContent='Receiving your backup'; }
    async function startRestore(data) {
        card.querySelector('[data-progress-title]').textContent='Restoring your website';show('Backup verified. Creating your safety backup…',65,'safety');
        var started=await request('restore',{confirmation:data.mode==='restore'?'RESTORE':'MIGRATE'});progressToken=started.progress_token;try{sessionStorage.setItem(storageKey+':progress',progressToken);}catch(error){}restoring=true;remember(null);await pollRestore();
    }
    async function prepare() {
        for(;;){var data=await request('prepare');var receiving=data.phase==='cloud';var percentage=receiving?data.progress*.2:20+data.progress*.45;
            card.querySelector('[data-progress-title]').textContent=receiving?'Receiving your backup':'Verifying your backup';show(data.message,percentage,receiving?'receive':'verify');
            if(data.phase==='ready') { if(data.automatic_restore){await startRestore(data);return;}renderReview(data);return; }
            if(data.phase==='started'){restoring=true;await pollRestore();return;}
            if(data.phase==='error')throw new Error('This import ended. Start again with your backup set.');
            if(data.worker_busy)await new Promise(function(resolve){setTimeout(resolve,1000);});
        }
    }
    function renderReview(data) {var review=card.querySelector('[data-import-review]');review.hidden=false;var list=card.querySelector('[data-import-summary]');list.replaceChildren();[['Backup website',data.source_url],['Restore to',data.target_url],['Backup set',data.parts+' parts · '+data.size]].forEach(function(row){var term=document.createElement('dt');term.textContent=row[0];var value=document.createElement('dd');value.textContent=row[1];list.append(term,value);});card.querySelector('[data-import-confirm-label]').textContent='Type '+(data.mode==='restore'?'RESTORE':'MIGRATE')+' to confirm';toggleBusy(false);resize();}
    async function pollRestore() {
        restoring=true;reveal('progress');toggleBusy(true);
        for(;;){var data=await request('restore_status');var safety=data.phase==='safety_backup';card.querySelector('[data-progress-title]').textContent=safety?'Creating a safety backup':'Restoring your website';show(data.message,safety?65:75+data.progress*.25,safety?'safety':'restore');
            if(!data.active){if(data.state!=='success'){restoring=false;session=null;remember(null);reset.textContent='Choose another backup';throw new Error(data.message||'The restore needs attention.');}card.querySelector('[data-progress-title]').textContent='Website restored';card.querySelector('[data-progress-description]').textContent='Your backup has been restored to '+card.dataset.host+'. Use the restored website’s login details.';show(data.message,100,'done');restoring=false;session=null;remember(null);try{sessionStorage.removeItem(storageKey+':progress');}catch(error){}toggleBusy(false);reset.hidden=false;card.querySelector('[data-restored-site]').hidden=false;var connection=card.querySelector('[data-reconnect-status]');connection.hidden=false;connection.textContent=data.connection_message||'Restoration verified. You can connect to Geckada from Overview.';card.querySelector('[data-reconnect-link]').hidden=data.connection_state==='reconnected'||data.connection_state==='paused';return;}
            await new Promise(function(resolve){setTimeout(resolve,4000);});
        }
    }
    pick.addEventListener('submit',async function(event){event.preventDefault();if(busy)return;begin();try{var created=await request('cloud_create',{backup:pick.elements.backup.value,recovery_key:await recoveryKey(pick.elements.cloud_recovery_key),replace_target:card.dataset.target});session=created.session;remember(session);await prepare();}catch(error){fail(error);}finally{toggleBusy(false);}});
    upload.addEventListener('invalid',function(event){var details=event.target.closest('details');if(details)details.open=true;resize();},true);
    upload.addEventListener('submit',async function(event){event.preventDefault();if(busy)return;var files=Array.from(upload.elements.backup_set.files);begin();try{if(!session){var created=await request('create',{mode:'migrate',recovery_key:await recoveryKey(upload.elements.recovery_key),replace_target:card.dataset.target});session=created.session;remember(session);}var state=await request('status');var total=files.reduce(function(sum,file){return sum+file.size;},0),completed=0;for(var file of files){var old=(state.files||[]).find(function(item){return item.name===file.name&&item.total===file.size;});var offset=old?old.offset:0;while(offset<file.size){show('Uploading '+file.name+'…',(completed+offset)/total*20,'receive');var chunk=await request('chunk',{filename:file.name,total:String(file.size),offset:String(offset),chunk:file.slice(offset,Math.min(offset+1024*1024,file.size))});if(chunk.offset<=offset)throw new Error('The upload did not advance. Resume to retry.');offset=chunk.offset;}completed+=file.size;}await prepare();}catch(error){fail(error);}finally{toggleBusy(false);}});
    card.querySelector('[data-import-confirm]').addEventListener('submit',async function(event){event.preventDefault();toggleBusy(true);try{var started=await request('restore',{confirmation:event.target.elements.confirmation.value});progressToken=started.progress_token;try{sessionStorage.setItem(storageKey+':progress',progressToken);}catch(error){}card.querySelector('[data-import-review]').hidden=true;await pollRestore();}catch(error){fail(error);}finally{toggleBusy(false);}});
    retry.addEventListener('click',async function(){errorBox.hidden=true;retry.hidden=true;toggleBusy(true);try{if(restoring)await pollRestore();else if(session){var state=await request('status');if(state.phase==='upload'){reveal('upload');card.querySelector('[data-upload-feedback]').textContent='Reselect the same files to resume.';}else await prepare();}}catch(error){fail(error);}finally{toggleBusy(false);}});
    reset.addEventListener('click',async function(){if(busy)return;toggleBusy(true);try{if(session){var state=await request('status');if(state.phase!=='started')await request('discard');}session=null;remember(null);progressToken='';try{sessionStorage.removeItem(storageKey+':progress');}catch(error){}restoring=false;upload.reset();pick.reset();card.querySelector('[data-import-review]').hidden=true;card.querySelector('[data-restored-site]').hidden=true;card.querySelector('[data-reconnect-status]').hidden=true;card.querySelector('[data-reconnect-link]').hidden=true;reveal('start');}catch(error){fail(error);}finally{toggleBusy(false);}});
    (async function(){resize();try{session=sessionStorage.getItem(storageKey);progressToken=sessionStorage.getItem(storageKey+':progress')||'';}catch(error){}try{if(card.dataset.restoring==='yes'){await pollRestore();return;}progressToken='';try{sessionStorage.removeItem(storageKey+':progress');}catch(error){}if(session){begin();var state=await request('status');if(state.phase==='started'){remember(null);await pollRestore();}else if(state.phase==='upload'){reveal('upload');}else await prepare();}}catch(error){fail(error);}finally{toggleBusy(false);}})();
})();
