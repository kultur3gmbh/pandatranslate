(function () {
    'use strict';
    var config = window.PandaTranslateTexts; if (!config) return;
    var filters = document.querySelector('[data-text-filters]'), body = document.querySelector('[data-text-rows]'), message = document.querySelector('[data-text-message]'), rows = [], offset = 0, generation = 0;
    var dialog = document.createElement('dialog'); dialog.style.cssText = 'width:min(900px,90vw);max-height:90vh;overflow:auto;border:1px solid #c3c4c7;border-radius:8px;'; document.body.appendChild(dialog);
    if (config.canCollect) {
        var collect = document.createElement('button'), pause = document.createElement('button'), running = false, job = '', storageKey = 'pandatranslate-static-' + config.url;
        try { job = sessionStorage.getItem(storageKey) || ''; } catch(e) {}
        collect.type = pause.type = 'button'; pause.style.display = 'none'; collect.className = pause.className = 'contactpanda-large-action'; collect.textContent = job ? config.labels.resume : config.labels.collect; collect.dataset.contactpandaAction = 'refresh'; collect.dataset.contactpandaActionMode = 'labelled'; pause.textContent = config.labels.pause; pause.dataset.contactpandaAction = 'deactivate'; pause.dataset.contactpandaActionMode = 'labelled'; pause.hidden = true; pause.style.display = 'none';
        document.querySelector('[data-text-collection]').append(collect, pause); ContactPandaAdminUI.enhance(collect); ContactPandaAdminUI.enhance(pause); pause.onclick = function () { running = false; pause.hidden = true; pause.style.display = 'none'; collect.textContent = config.labels.resume; };
        collect.onclick = function () {
            running = true; collect.disabled = true; pause.hidden = false; pause.style.display = '';
            function step() { fetch(config.url + '/collect', {method:'POST',headers:{'Content-Type':'application/json','X-WP-Nonce':config.nonce},body:JSON.stringify({job:job})}).then(function(r){return r.json().then(function(d){if(!r.ok){var error=new Error(d.message);error.code=d.code;throw error;}return d;});}).then(function(data){job=data.job;try{sessionStorage.setItem(storageKey,job);}catch(e){}message.textContent=config.labels.collectionProgress.replace('%1$d',data.processed).replace('%2$d',data.total).replace('%3$d',data.created).replace('%4$d',data.errors);if(data.done){running=false;job='';try{sessionStorage.removeItem(storageKey);}catch(e){}message.textContent=config.labels.collected+' '+message.textContent;collect.textContent=config.labels.collect;load();}if(running)step();else{collect.disabled=false;pause.hidden=true;}}).catch(function(e){running=false;message.textContent=e.message;collect.disabled=false;pause.hidden=true;if(e.code==='pandatranslate_inventory_expired'){job='';try{sessionStorage.removeItem(storageKey);}catch(ignored){}}collect.textContent=job?config.labels.resume:config.labels.collect;}); } step();
        };
    }
    function api(method, data, endpoint = config.url) {
        var url = new URL(endpoint, window.location.href);
        if (method === 'GET') Object.entries(data).forEach(function (entry) { url.searchParams.set(entry[0], entry[1]); });
        return fetch(url, {
            method: method,
            headers: {'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce},
            body: method === 'POST' ? JSON.stringify(data) : undefined
        }).then(function (response) {
            return response.json().then(function (result) {
                if (!response.ok) throw new Error(result.message);
                return result;
            });
        });
    }
    function action(label, type, callback) { var b = document.createElement('button'); b.type = 'button'; b.className = 'contactpanda-large-action'; b.dataset.contactpandaAction = type; b.dataset.contactpandaActionMode = 'labelled'; b.textContent = label; b.onclick = callback; return b; }
    function sourceDetails(row) {
        var details = [];
        if (row.source_details) details.push(row.source_details);
        if (row.post_ids && row.post_ids.length) details.push(config.labels.postIds + ': ' + row.post_ids.join(', '));
        if (row.menu_item_id) details.push(config.labels.menuItemId + ': ' + row.menu_item_id);
        return details.join(' · ');
    }
    function encode(text) {
        return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\[\[PT:/g, '&#91;[PT:');
    }
    function edit(row) {
        dialog.replaceChildren();
        var form = document.createElement('form'), heading = document.createElement('h2');
        var close = action(config.labels.close, 'cancel', function () { dialog.close(); });
        if (row.last_error) {
            var error = document.createElement('p');
            error.setAttribute('role', 'status');
            error.textContent = config.labels.lastError + ': ' + row.last_error;
            form.appendChild(error);
        }
        heading.textContent = config.labels.edit;
        var detail = document.createElement('p');
        detail.textContent = sourceDetails(row);
        detail.hidden = !detail.textContent;
        var source = document.createElement('textarea'), sourceLabel = document.createElement('label');
        sourceLabel.textContent = config.labels.source;
        source.value = row.source_text;
        source.readOnly = true;
        source.rows = 4;
        source.style.cssText = 'display:block;width:100%;box-sizing:border-box;';
        sourceLabel.append(source);
        form.append(sourceLabel);
        var fields = document.createElement('fieldset'), legend = document.createElement('legend');
        legend.textContent = config.labels.translation;
        fields.append(legend);
        var inputs = row.editor_parts.map(function (part) {
            if (Object.prototype.hasOwnProperty.call(part, 'keep')) return null;
            var input = document.createElement('textarea');
            input.value = part.text;
            input.rows = part.text.length > 100 ? 3 : 1;
            input.setAttribute('aria-label', config.labels.translation);
            input.style.cssText = 'display:block;width:100%;box-sizing:border-box;margin-bottom:6px;';
            fields.append(input);
            return input;
        });
        form.append(fields);
        var notice = document.createElement('p');
        notice.setAttribute('role', 'status');
        var save = action(config.labels.save, 'save', function () {
            var status = row.status;
            if (status === 'untranslated' || (status === 'published' && !config.canPublish)) status = 'reviewed';
            saveText(status);
        });
        var publish = action(config.labels.publish, 'publish', function () { saveText('published'); });
        function saveText(status) {
            save.disabled = publish.disabled = true;
            notice.textContent = '';
            var item = {key: row.unit_key, language: row.target_language, revision: row.revision, status: status};
            var changed = inputs.some(function (input, index) { return input && input.value !== row.editor_parts[index].text; });
            if (changed) item.text = row.editor_parts.map(function (part, index) {
                if (!inputs[index]) return part.keep;
                return inputs[index].value === part.text ? part.original : encode(inputs[index].value);
            }).join('');
            api('POST', {items: [item]}).then(function (result) {
                if (!result[0].saved) throw new Error(result[0].error);
                dialog.close();
                load();
            }).catch(function (error) {
                notice.textContent = error.message;
            }).finally(function () { save.disabled = publish.disabled = false; });
        }
        form.append(save);
        if (config.canPublish && row.status !== 'published') form.append(publish);
        form.append(notice);
        dialog.append(close, heading, detail, form);
        ContactPandaAdminUI.enhance(dialog);
        dialog.showModal();
    }
    function cell(tr, value) {
        var td = document.createElement('td');
        td.textContent = value;
        td.style.cssText = 'white-space:pre-wrap;overflow-wrap:anywhere;max-width:30vw;';
        tr.append(td);
        return td;
    }
    function renderRow(index, compact) {
        var row = rows[index], tr = document.createElement('tr'), check = document.createElement('input');
        check.type = 'checkbox';
        check.dataset.index = index;
        check.setAttribute('aria-label', config.labels.select + ': ' + row.source_text.slice(0, 80));
        cell(tr, '').append(check);
        var details = sourceDetails(row);
        cell(tr, compact && details ? details : row.source_text + (details ? '\n' + details : ''));
        cell(tr, compact ? '' : row.translated_text);
        cell(tr, compact ? '' : config.statusLabels[row.status] || row.status);
        var editButton = action(config.labels.edit, 'edit', function () { edit(row); });
        editButton.className = 'contactpanda-list-action';
        editButton.dataset.contactpandaActionMode = 'icon';
        editButton.setAttribute('aria-label', config.labels.edit);
        editButton.title = config.labels.edit;
        editButton.textContent = '';
        cell(tr, '').append(editButton);
        return tr;
    }
    function renderRows() {
        body.replaceChildren();
        var groups = new Map();
        rows.forEach(function (row, index) {
            var key = ['page', 'dynamic'].includes(row.source_kind) ? JSON.stringify([row.target_language, row.source_kind, row.source_domain, row.source_hash, row.translated_html, row.status, row.last_error]) : index;
            if (!groups.has(key)) groups.set(key, []);
            groups.get(key).push(index);
        });
        groups.forEach(function (indices) {
            if (indices.length === 1) {
                body.append(renderRow(indices[0], false));
                return;
            }
            var first = rows[indices[0]], tr = document.createElement('tr'), details = document.createElement('details');
            var summary = document.createElement('summary');
            summary.textContent = first.source_text + ' · ' + config.labels.entries + ' ' + indices.length;
            details.append(summary);
            cell(tr, '');
            cell(tr, '').append(details);
            cell(tr, first.translated_text);
            cell(tr, config.statusLabels[first.status] || first.status);
            cell(tr, '');
            body.append(tr);
            var members = indices.map(function (index) {
                var row = renderRow(index, true);
                row.hidden = true;
                body.append(row);
                return row;
            });
            details.addEventListener('toggle', function () {
                members.forEach(function (row) {
                    row.hidden = !details.open;
                    if (row.hidden) row.querySelector('input').checked = false;
                });
                document.querySelector('[data-text-all]').checked = false;
            });
        });
        ContactPandaAdminUI.enhance(body);
    }
    function load() {
        var version = ++generation, query = Object.fromEntries(new FormData(filters));
        query.offset = offset;
        api('GET', query).then(function (data) {
            if (version !== generation) return;
            rows = data;
            renderRows();
            document.querySelector('[data-text-prev]').disabled = offset === 0;
            document.querySelector('[data-text-next]').disabled = data.length < 50;
            document.querySelector('[data-text-all]').checked = false;
        }).catch(function (error) { if (version === generation) message.textContent = error.message; });
    }
    var bulkPublish = document.querySelector('[data-text-publish-drafts]');
    if (bulkPublish) {
        var languageFilter = filters.elements.namedItem('language');
        var progress = document.querySelector('[data-text-publish-progress]');
        bulkPublish.onclick = async function () {
            var language = languageFilter.value;
            if (!language) return;
            var languageName = languageFilter.selectedOptions[0].dataset.languageName || language.toUpperCase();
            if (!window.confirm(config.bulkLabels.confirm.replace('%s', languageName))) return;
            var request = {language: language, cursor: 0};
            var published = 0, remaining = 0, errors = new Map();
            function showStatus(label) {
                var counts = config.bulkLabels.counts.replace('%1$d', published.toLocaleString())
                    .replace('%2$d', remaining.toLocaleString());
                progress.textContent = languageName + ' · ' + label + ' ' + counts;
            }
            bulkPublish.disabled = true;
            progress.hidden = false;
            showStatus(config.bulkLabels.working);
            try {
                var result;
                do {
                    result = await api('POST', request, config.bulkUrl);
                    published += result.published;
                    Object.entries(result.errors).forEach(function (entry) {
                        remaining += entry[1];
                        errors.set(entry[0], (errors.get(entry[0]) || 0) + entry[1]);
                    });
                    request.cursor = result.cursor;
                    request.through = result.through;
                    showStatus(config.bulkLabels.working);
                } while (!result.done);
                showStatus(config.bulkLabels.finished);
                if (errors.size) {
                    progress.append(' ' + Array.from(errors, function (entry) {
                        return entry[0] + ' (' + entry[1].toLocaleString() + ')';
                    }).join(' · '));
                }
            } catch (error) {
                showStatus(error.message);
            } finally {
                bulkPublish.disabled = false;
                if (languageFilter.value === language) {
                    offset = 0;
                    load();
                }
            }
        };
    }
    if (!config.canPublish) document.querySelector('[data-text-publish]').hidden = true;
    filters.onsubmit=function(e){e.preventDefault();offset=0;load();};document.querySelector('[data-text-prev]').onclick=function(){offset=Math.max(0,offset-50);load();};document.querySelector('[data-text-next]').onclick=function(){offset+=50;load();};
    document.querySelector('[data-text-all]').onchange=function(){var checked=this.checked;body.querySelectorAll('tr:not([hidden]) input[type=checkbox]').forEach(function(n){n.checked=checked;});};
    document.querySelector('[data-text-publish]').onclick=function(){var button=this,items=Array.from(body.querySelectorAll('input:checked')).map(function(n){var r=rows[Number(n.dataset.index)];return{key:r.unit_key,language:r.target_language,revision:r.revision,status:'published'};});if(!items.length)return;button.disabled=true;api('POST',{items:items}).then(function(result){message.textContent=result.every(function(r){return r.saved;})?config.labels.saved:result.filter(function(r){return !r.saved;}).map(function(r){return r.error;}).join(' ');load();}).catch(function(e){message.textContent=e.message;}).finally(function(){button.disabled=false;});}; load();
}());
