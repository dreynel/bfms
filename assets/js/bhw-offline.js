/**
 * assets/js/bhw-offline.js
 * Offline-First IndexedDB Storage & Auto-Sync Engine for BHW Field Data Collection
 * Smart Barangay Socio-Economic Profiling and Social Services Allocation System for P.D. Monfort North
 */
(function () {
    'use strict';

    const DB_NAME = 'BFMS_BHW_OfflineDB';
    const DB_VERSION = 1;
    const STORE_HOUSEHOLDS = 'offline_households';
    const STORE_RESIDENTS = 'offline_residents';
    const STORE_META = 'offline_meta';

    const cfg = window.BFMS_OFFLINE_CONFIG || {
        syncUrl: 'index.php?page=bhw/sync',
        offlinePageUrl: 'index.php?page=bhw/offline',
        swUrl: 'sw.js',
        user: { id: 0, fullName: 'BHW', sitioId: 0, sitioName: 'Assigned Sitio' }
    };

    let dbPromise = null;
    let isSyncing = false;
    let autoSyncTimer = null;

    function generateUUID() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
            const r = (Math.random() * 16) | 0;
            const v = c === 'x' ? r : (r & 0x3) | 0x8;
            return v.toString(16);
        });
    }

    function openDB() {
        if (dbPromise) return dbPromise;
        dbPromise = new Promise((resolve, reject) => {
            if (!('indexedDB' in window)) {
                reject(new Error('IndexedDB is not supported in this browser.'));
                return;
            }
            const req = indexedDB.open(DB_NAME, DB_VERSION);
            req.onupgradeneeded = (e) => {
                const db = e.target.result;
                if (!db.objectStoreNames.contains(STORE_HOUSEHOLDS)) {
                    const hhStore = db.createObjectStore(STORE_HOUSEHOLDS, { keyPath: 'client_uuid' });
                    hhStore.createIndex('sync_status', 'sync_status', { unique: false });
                    hhStore.createIndex('collected_at', 'collected_at', { unique: false });
                }
                if (!db.objectStoreNames.contains(STORE_RESIDENTS)) {
                    const resStore = db.createObjectStore(STORE_RESIDENTS, { keyPath: 'client_uuid' });
                    resStore.createIndex('sync_status', 'sync_status', { unique: false });
                    resStore.createIndex('collected_at', 'collected_at', { unique: false });
                }
                if (!db.objectStoreNames.contains(STORE_META)) {
                    db.createObjectStore(STORE_META, { keyPath: 'key' });
                }
            };
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error || new Error('Failed to open local offline database.'));
        });
        return dbPromise;
    }

    function dbTx(storeName, mode, operation) {
        return openDB().then((db) => new Promise((resolve, reject) => {
            const tx = db.transaction(storeName, mode);
            const store = tx.objectStore(storeName);
            const req = operation(store);
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error);
        }));
    }

    async function getAll(storeName) {
        return dbTx(storeName, 'readonly', (store) => store.getAll());
    }

    async function putItem(storeName, item) {
        return dbTx(storeName, 'readwrite', (store) => store.put(item));
    }

    async function deleteItem(storeName, key) {
        return dbTx(storeName, 'readwrite', (store) => store.delete(key));
    }

    async function getMeta(key) {
        try {
            const res = await dbTx(STORE_META, 'readonly', (store) => store.get(key));
            return res ? res.value : null;
        } catch (e) {
            return null;
        }
    }

    async function setMeta(key, value) {
        try {
            await putItem(STORE_META, { key, value, updated_at: new Date().toISOString() });
        } catch (e) {
            // ignore
        }
    }

    /**
     * Compress image file client-side (max 1024px, JPEG 0.72) so photos fit cleanly in IndexedDB
     * and upload reliably over weak mobile signals.
     */
    function compressImageToDataUrl(file, maxDim = 1024, quality = 0.72) {
        return new Promise((resolve) => {
            if (!file || !file.type || !file.type.startsWith('image/')) {
                resolve(null);
                return;
            }
            const reader = new FileReader();
            reader.onload = (ev) => {
                const img = new Image();
                img.onload = () => {
                    let w = img.width;
                    let h = img.height;
                    if (w > maxDim || h > maxDim) {
                        if (w > h) {
                            h = Math.round((h * maxDim) / w);
                            w = maxDim;
                        } else {
                            w = Math.round((w * maxDim) / h);
                            h = maxDim;
                        }
                    }
                    const canvas = document.createElement('canvas');
                    canvas.width = w;
                    canvas.height = h;
                    const ctx = canvas.getContext('2d');
                    ctx.drawImage(img, 0, 0, w, h);
                    try {
                        resolve(canvas.toDataURL('image/jpeg', quality));
                    } catch (e) {
                        resolve(ev.target.result);
                    }
                };
                img.onerror = () => resolve(null);
                img.src = ev.target.result;
            };
            reader.onerror = () => resolve(null);
            reader.readAsDataURL(file);
        });
    }

    /**
     * Save Household record locally in IndexedDB
     */
    async function saveHouseholdLocally(data) {
        const nowIso = new Date().toISOString();
        const uuid = data.client_uuid || generateUUID();
        const tempNo = data.household_no && data.household_no.trim() !== ''
            ? data.household_no.trim()
            : 'OFFLINE-HH-' + uuid.slice(0, 8).toUpperCase();

        const record = {
            client_uuid: uuid,
            household_no: tempNo,
            sitio_id: Number(data.sitio_id || cfg.user.sitioId || 0),
            address_line: (data.address_line || '').trim(),
            total_members: Math.max(1, Number(data.total_members || 1)),
            house_structure: data.house_structure || 'Concrete',
            sanitation_facility: data.sanitation_facility || 'Water-sealed Toilet',
            water_source: data.water_source || 'Piped Water / Tap',
            electricity_access: data.electricity_access ? 1 : 0,
            waste_management: data.waste_management || 'Barangay Garbage Collection',
            bhw_notes: (data.bhw_notes || '').trim(),
            house_photo_data: data.house_photo_data || null,
            bhw_doc_photo_data: data.bhw_doc_photo_data || null,
            collected_at: data.collected_at || nowIso,
            collected_by_user_id: cfg.user.id,
            sync_status: 'pending',
            sync_message: 'Saved locally on device (awaiting sync)',
            server_household_no: null
        };

        await putItem(STORE_HOUSEHOLDS, record);
        await refreshBadgesAndUI();
        return record;
    }

    /**
     * Save Resident (with Socio-Economic & PWD data) locally in IndexedDB
     */
    async function saveResidentLocally(data) {
        const nowIso = new Date().toISOString();
        const uuid = data.client_uuid || generateUUID();
        const record = {
            client_uuid: uuid,
            household_client_uuid: data.household_client_uuid || null,
            household_no: (data.household_no || '').trim() || null,
            sitio_id: Number(data.sitio_id || cfg.user.sitioId || 0),
            address_line: (data.address_line || '').trim(),
            family_role: (data.family_role || 'Member').trim(),
            is_head_of_family: data.is_head_of_family ? 1 : 0,
            family_members_count: Math.max(1, Number(data.family_members_count || 1)),

            first_name: (data.first_name || '').trim(),
            middle_name: (data.middle_name || '').trim(),
            last_name: (data.last_name || '').trim(),
            suffix: (data.suffix || '').trim(),
            nickname: (data.nickname || '').trim(),
            gender: data.gender || 'Male',
            civil_status: data.civil_status || 'Single',
            birth_date: data.birth_date || '',
            age: Number(data.age || 0),
            contact_no: (data.contact_no || '').trim(),
            email: (data.email || '').trim(),

            // PWD Information
            is_pwd: data.is_pwd ? 1 : 0,
            pwd_type: (data.pwd_type || '').trim(),
            pwd_id_no: (data.pwd_id_no || '').trim(),
            pwd_id_photo_data: data.pwd_id_photo_data || null,

            // Socio-Economic & Vulnerability
            is_solo_parent: data.is_solo_parent ? 1 : 0,
            solo_parent_id_no: (data.solo_parent_id_no || '').trim(),
            dependent_children_count: Number(data.dependent_children_count || 0),
            is_indigent: data.is_indigent ? 1 : 0,
            monthly_income: Number(data.monthly_income || 0),
            income_source: (data.income_source || '').trim(),
            is_senior: data.is_senior ? 1 : 0,
            senior_id_no: (data.senior_id_no || '').trim(),
            is_4ps: data.is_4ps ? 1 : 0,
            four_ps_id_no: (data.four_ps_id_no || '').trim(),
            is_student: data.is_student ? 1 : 0,
            school_name: (data.school_name || '').trim(),
            student_id_no: (data.student_id_no || '').trim(),
            is_youth: data.is_youth ? 1 : 0,
            is_voter: data.is_voter ? 1 : 0,
            precinct_no: (data.precinct_no || '').trim(),
            employment_status: data.employment_status || 'Unemployed',
            occupation: (data.occupation || '').trim(),
            education_level: (data.education_level || '').trim(),

            // Health & Emergency
            blood_type: (data.blood_type || '').trim(),
            medical_conditions: (data.medical_conditions || '').trim(),
            philhealth_no: (data.philhealth_no || '').trim(),
            emergency_contact_name: (data.emergency_contact_name || '').trim(),
            emergency_contact_no: (data.emergency_contact_no || '').trim(),
            photo_data: data.photo_data || null,

            collected_at: data.collected_at || nowIso,
            collected_by_user_id: cfg.user.id,
            sync_status: 'pending',
            sync_message: 'Saved locally on device (awaiting sync)',
            server_resident_code: null
        };

        await putItem(STORE_RESIDENTS, record);
        await refreshBadgesAndUI();
        return record;
    }

    async function getPendingCounts() {
        const [households, residents] = await Promise.all([
            getAll(STORE_HOUSEHOLDS),
            getAll(STORE_RESIDENTS)
        ]);
        const pendingHh = households.filter((h) => h.sync_status === 'pending' || h.sync_status === 'error');
        const pendingRes = residents.filter((r) => r.sync_status === 'pending' || r.sync_status === 'error');
        const syncedHh = households.filter((h) => h.sync_status === 'synced' || h.sync_status === 'duplicate_skipped');
        const syncedRes = residents.filter((r) => r.sync_status === 'synced' || r.sync_status === 'duplicate_skipped');
        return {
            households,
            residents,
            pendingHouseholds: pendingHh,
            pendingResidents: pendingRes,
            pendingTotal: pendingHh.length + pendingRes.length,
            syncedTotal: syncedHh.length + syncedRes.length
        };
    }

    /**
     * Synchronize all pending local records with the central database.
     * Prevents concurrent runs and preserves any failed records safely in IndexedDB.
     */
    async function syncPendingData(options = { silent: false }) {
        if (isSyncing) return { skipped: true, reason: 'already_syncing' };
        if (!navigator.onLine) {
            updateConnectionIndicators();
            return { skipped: true, reason: 'offline' };
        }

        const counts = await getPendingCounts();
        if (counts.pendingTotal === 0) {
            await refreshBadgesAndUI();
            return { synced: 0, skipped: 0, errors: 0 };
        }

        isSyncing = true;
        dispatchSyncEvent('sync-start', { pendingTotal: counts.pendingTotal });

        try {
            // Mark records as syncing
            for (const hh of counts.pendingHouseholds) {
                hh.sync_status = 'syncing';
                await putItem(STORE_HOUSEHOLDS, hh);
            }
            for (const res of counts.pendingResidents) {
                res.sync_status = 'syncing';
                await putItem(STORE_RESIDENTS, res);
            }
            await refreshBadgesAndUI();

            const response = await fetch(cfg.syncUrl, {
                method: 'POST',
                credentials: 'include',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({
                    households: counts.pendingHouseholds,
                    residents: counts.pendingResidents
                })
            });

            if (!response.ok) {
                throw new Error('Server returned HTTP ' + response.status + '. Please ensure you are logged in.');
            }

            const result = await response.json();
            if (!result || result.ok !== true) {
                throw new Error((result && result.message) || 'Unexpected sync response from server.');
            }

            let syncedCount = 0;
            let dupCount = 0;
            let errorCount = 0;

            // Update household statuses
            const hhResults = result.households || {};
            for (const hh of counts.pendingHouseholds) {
                const r = hhResults[hh.client_uuid];
                if (r && (r.status === 'synced' || r.status === 'already_synced')) {
                    hh.sync_status = 'synced';
                    hh.server_household_no = r.household_no || hh.household_no;
                    hh.sync_message = r.message || ('Synced as ' + hh.server_household_no);
                    hh.synced_at = new Date().toISOString();
                    syncedCount++;
                } else if (r && r.status === 'duplicate_skipped') {
                    hh.sync_status = 'duplicate_skipped';
                    hh.server_household_no = r.household_no || hh.household_no;
                    hh.sync_message = r.message || 'Matched existing household (duplicate prevented)';
                    hh.synced_at = new Date().toISOString();
                    dupCount++;
                } else {
                    hh.sync_status = 'error';
                    hh.sync_message = (r && r.message) || 'Sync failed; kept safely on device for retry.';
                    errorCount++;
                }
                await putItem(STORE_HOUSEHOLDS, hh);
            }

            // Update resident statuses
            const resResults = result.residents || {};
            for (const res of counts.pendingResidents) {
                const r = resResults[res.client_uuid];
                if (r && (r.status === 'synced' || r.status === 'already_synced')) {
                    res.sync_status = 'synced';
                    res.server_resident_code = r.resident_code || '';
                    if (r.household_no) res.household_no = r.household_no;
                    res.sync_message = r.message || ('Synced as ' + res.server_resident_code);
                    res.synced_at = new Date().toISOString();
                    syncedCount++;
                } else if (r && r.status === 'duplicate_skipped') {
                    res.sync_status = 'duplicate_skipped';
                    res.server_resident_code = r.resident_code || '';
                    res.sync_message = r.message || 'Existing resident matched (duplicate prevented)';
                    res.synced_at = new Date().toISOString();
                    dupCount++;
                } else {
                    res.sync_status = 'error';
                    res.sync_message = (r && r.message) || 'Sync failed; kept safely on device for retry.';
                    errorCount++;
                }
                await putItem(STORE_RESIDENTS, res);
            }

            await setMeta('last_sync_at', new Date().toISOString());
            await refreshBadgesAndUI();

            const summary = { synced: syncedCount, duplicates: dupCount, errors: errorCount };
            dispatchSyncEvent('sync-complete', summary);

            if (!options.silent && (syncedCount > 0 || dupCount > 0)) {
                showToast(
                    'Offline Sync Complete',
                    `${syncedCount} record(s) synced to central database` + (dupCount > 0 ? ` (${dupCount} duplicate(s) safely prevented).` : '.'),
                    errorCount > 0 ? 'warning' : 'success'
                );
            }
            return summary;
        } catch (err) {
            // Revert 'syncing' records back to 'pending' so NO data is lost!
            for (const hh of counts.pendingHouseholds) {
                if (hh.sync_status === 'syncing') {
                    hh.sync_status = 'pending';
                    hh.sync_message = 'Waiting for stable connection (' + err.message + ')';
                    await putItem(STORE_HOUSEHOLDS, hh);
                }
            }
            for (const res of counts.pendingResidents) {
                if (res.sync_status === 'syncing') {
                    res.sync_status = 'pending';
                    res.sync_message = 'Waiting for stable connection (' + err.message + ')';
                    await putItem(STORE_RESIDENTS, res);
                }
            }
            await refreshBadgesAndUI();
            dispatchSyncEvent('sync-error', { message: err.message });
            if (!options.silent) {
                showToast('Sync Deferred', 'Records remain safely saved on this device. Will retry automatically when connection is stable.', 'warning');
            }
            return { error: err.message };
        } finally {
            isSyncing = false;
        }
    }

    async function clearSyncedRecords() {
        const [households, residents] = await Promise.all([
            getAll(STORE_HOUSEHOLDS),
            getAll(STORE_RESIDENTS)
        ]);
        for (const h of households) {
            if (h.sync_status === 'synced' || h.sync_status === 'duplicate_skipped') {
                await deleteItem(STORE_HOUSEHOLDS, h.client_uuid);
            }
        }
        for (const r of residents) {
            if (r.sync_status === 'synced' || r.sync_status === 'duplicate_skipped') {
                await deleteItem(STORE_RESIDENTS, r.client_uuid);
            }
        }
        await refreshBadgesAndUI();
    }

    async function exportBackupJson() {
        const [households, residents] = await Promise.all([
            getAll(STORE_HOUSEHOLDS),
            getAll(STORE_RESIDENTS)
        ]);
        const payload = {
            exported_at: new Date().toISOString(),
            bhw_user: cfg.user,
            households,
            residents
        };
        const blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'bhw-offline-backup-' + new Date().toISOString().slice(0, 10) + '.json';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
    }

    function updateConnectionIndicators() {
        const online = navigator.onLine;
        const dot = document.getElementById('bhwNetDot');
        const label = document.getElementById('bhwNetLabel');
        const pill = document.getElementById('bhwNavbarSyncPill');

        if (dot) {
            dot.className = 'rounded-circle d-inline-block ' + (online ? 'bg-success' : 'bg-danger');
        }
        if (label) {
            label.textContent = online ? 'Online' : 'Offline Mode';
        }
        if (pill) {
            pill.classList.toggle('btn-outline-success', online);
            pill.classList.toggle('btn-warning', !online);
            pill.classList.toggle('text-dark', !online);
        }
    }

    async function refreshBadgesAndUI() {
        updateConnectionIndicators();
        try {
            const counts = await getPendingCounts();
            const badgeIds = ['sidebarOfflinePendingBadge', 'bhwNavbarPendingCount', 'dashOfflinePendingBadge'];
            badgeIds.forEach((id) => {
                const el = document.getElementById(id);
                if (!el) return;
                if (counts.pendingTotal > 0) {
                    el.textContent = counts.pendingTotal;
                    el.classList.remove('d-none');
                } else {
                    el.classList.add('d-none');
                }
            });
            dispatchSyncEvent('queue-updated', counts);
        } catch (e) {
            // ignore
        }
    }

    function dispatchSyncEvent(name, detail) {
        window.dispatchEvent(new CustomEvent('bfms:' + name, { detail }));
    }

    function showToast(title, message, variant = 'success') {
        let container = document.getElementById('bfmsOfflineToastContainer');
        if (!container) {
            container = document.createElement('div');
            container.id = 'bfmsOfflineToastContainer';
            container.className = 'toast-container position-fixed bottom-0 end-0 p-3';
            container.style.zIndex = '1090';
            document.body.appendChild(container);
        }
        const bg = variant === 'success' ? 'text-bg-success' : (variant === 'danger' ? 'text-bg-danger' : 'text-bg-warning');
        const toastEl = document.createElement('div');
        toastEl.className = 'toast align-items-center border-0 shadow-lg ' + bg;
        toastEl.setAttribute('role', 'status');
        toastEl.innerHTML =
            '<div class="d-flex">' +
            '  <div class="toast-body"><strong>' + escapeHtml(title) + ':</strong> ' + escapeHtml(message) + '</div>' +
            '  <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>' +
            '</div>';
        container.appendChild(toastEl);
        if (typeof bootstrap !== 'undefined' && bootstrap.Toast) {
            const t = new bootstrap.Toast(toastEl, { delay: 5000 });
            t.show();
            toastEl.addEventListener('hidden.bs.toast', () => toastEl.remove());
        } else {
            setTimeout(() => toastEl.remove(), 5000);
        }
    }

    function escapeHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    /**
     * Register Service Worker & precache Offline Field Collector page
     */
    function registerServiceWorker() {
        if (!('serviceWorker' in navigator)) return;
        navigator.serviceWorker.register(cfg.swUrl).then((reg) => {
            const sendCacheMsg = (sw) => {
                if (sw && cfg.offlinePageUrl) {
                    sw.postMessage({ type: 'CACHE_OFFLINE_PAGE', url: cfg.offlinePageUrl });
                }
            };
            if (reg.active) sendCacheMsg(reg.active);
            reg.addEventListener('updatefound', () => {
                const nw = reg.installing;
                if (nw) {
                    nw.addEventListener('statechange', () => {
                        if (nw.state === 'activated') sendCacheMsg(nw);
                    });
                }
            });
        }).catch(() => {
            // Service worker registration requires HTTPS or localhost; IndexedDB still works seamlessly
        });
    }

    // Intercept standard Household / Resident forms when offline so BHW never loses data
    function attachStandardFormOfflineFallback() {
        const hhForm = document.getElementById('householdForm');
        if (hhForm && !hhForm.dataset.offlineBound) {
            hhForm.dataset.offlineBound = '1';
            hhForm.addEventListener('submit', async function (e) {
                if (navigator.onLine) return;
                e.preventDefault();
                const fd = new FormData(hhForm);
                const houseFile = document.getElementById('houseFileInput')?.files?.[0];
                const bhwFile = document.getElementById('bhwFileInput')?.files?.[0];
                const [houseData, bhwData] = await Promise.all([
                    compressImageToDataUrl(houseFile),
                    compressImageToDataUrl(bhwFile)
                ]);
                await saveHouseholdLocally({
                    household_no: fd.get('household_no'),
                    sitio_id: fd.get('sitio_id'),
                    address_line: fd.get('address_line'),
                    total_members: fd.get('total_members'),
                    house_structure: fd.get('house_structure'),
                    sanitation_facility: fd.get('sanitation_facility'),
                    water_source: fd.get('water_source'),
                    electricity_access: fd.get('electricity_access') ? 1 : 0,
                    waste_management: fd.get('waste_management'),
                    bhw_notes: fd.get('bhw_notes'),
                    house_photo_data: houseData,
                    bhw_doc_photo_data: bhwData
                });
                hhForm.reset();
                showToast('Saved Offline', 'No internet connection detected. Household survey was saved locally and will auto-sync once online.', 'warning');
            });
        }

        const resForm = document.getElementById('residentForm');
        if (resForm && !resForm.dataset.offlineBound) {
            resForm.dataset.offlineBound = '1';
            resForm.addEventListener('submit', async function (e) {
                if (navigator.onLine) return;
                e.preventDefault();
                const fd = new FormData(resForm);
                const pwdFile = resForm.querySelector('input[name="pwd_id_file"]')?.files?.[0];
                const photoFile = resForm.querySelector('input[name="photo_file"]')?.files?.[0];
                const [pwdData, photoData] = await Promise.all([
                    compressImageToDataUrl(pwdFile),
                    compressImageToDataUrl(photoFile)
                ]);
                await saveResidentLocally({
                    sitio_id: fd.get('sitio_id'),
                    household_no: fd.get('household_no'),
                    address_line: fd.get('address_line'),
                    family_role: fd.get('family_role') === 'Other' ? fd.get('custom_family_role') : fd.get('family_role'),
                    is_head_of_family: fd.get('is_head_of_family') ? 1 : 0,
                    first_name: fd.get('first_name'),
                    middle_name: fd.get('middle_name'),
                    last_name: fd.get('last_name'),
                    suffix: fd.get('suffix'),
                    nickname: fd.get('nickname'),
                    birth_date: fd.get('birth_date'),
                    age: fd.get('age'),
                    gender: fd.get('gender'),
                    civil_status: fd.get('civil_status'),
                    contact_no: fd.get('contact_no'),
                    email: fd.get('email'),
                    is_pwd: fd.get('is_pwd') ? 1 : 0,
                    pwd_type: fd.get('pwd_type'),
                    pwd_id_no: fd.get('pwd_id_no'),
                    pwd_id_photo_data: pwdData,
                    is_solo_parent: fd.get('is_solo_parent') ? 1 : 0,
                    solo_parent_id_no: fd.get('solo_parent_id_no'),
                    dependent_children_count: fd.get('dependent_children_count'),
                    is_indigent: fd.get('is_indigent') ? 1 : 0,
                    monthly_income: fd.get('monthly_income'),
                    income_source: fd.get('income_source'),
                    is_senior: fd.get('is_senior') ? 1 : 0,
                    senior_id_no: fd.get('senior_id_no'),
                    is_4ps: fd.get('is_4ps') ? 1 : 0,
                    four_ps_id_no: fd.get('four_ps_id_no'),
                    is_student: fd.get('is_student') ? 1 : 0,
                    school_name: fd.get('school_name'),
                    student_id_no: fd.get('student_id_no'),
                    is_voter: fd.get('is_voter') ? 1 : 0,
                    precinct_no: fd.get('precinct_no'),
                    employment_status: fd.get('employment_status'),
                    occupation: fd.get('occupation'),
                    education_level: fd.get('education_level'),
                    blood_type: fd.get('blood_type'),
                    medical_conditions: fd.get('medical_conditions'),
                    philhealth_no: fd.get('philhealth_no'),
                    emergency_contact_name: fd.get('emergency_contact_name'),
                    emergency_contact_no: fd.get('emergency_contact_no'),
                    photo_data: photoData
                });
                resForm.reset();
                showToast('Saved Offline', 'No internet connection detected. Resident & PWD profile saved locally and will auto-sync once online.', 'warning');
            });
        }
    }

    // Expose public API for views/bhw/offline_collect.php
    window.BFMSOffline = {
        STORE_HOUSEHOLDS,
        STORE_RESIDENTS,
        openDB,
        getAll,
        deleteItem,
        getMeta,
        setMeta,
        compressImageToDataUrl,
        saveHouseholdLocally,
        saveResidentLocally,
        getPendingCounts,
        syncPendingData,
        clearSyncedRecords,
        exportBackupJson,
        refreshBadgesAndUI,
        showToast,
        escapeHtml
    };

    document.addEventListener('DOMContentLoaded', function () {
        registerServiceWorker();
        attachStandardFormOfflineFallback();
        refreshBadgesAndUI();

        // Auto-sync on initial load if online and pending items exist
        if (navigator.onLine) {
            setTimeout(() => syncPendingData({ silent: false }), 1200);
        }

        // Auto-sync immediately whenever internet connection returns
        window.addEventListener('online', function () {
            updateConnectionIndicators();
            showToast('Connection Restored', 'Internet connection detected. Synchronizing offline BHW records...', 'success');
            setTimeout(() => syncPendingData({ silent: false }), 800);
        });

        window.addEventListener('offline', function () {
            updateConnectionIndicators();
            showToast('Offline Mode Active', 'No internet connection. All BHW household & resident records will be saved locally on this device.', 'warning');
        });

        // Periodic background retry every 30 seconds while online
        autoSyncTimer = setInterval(() => {
            if (navigator.onLine && !isSyncing) {
                syncPendingData({ silent: true });
            }
        }, 30000);
    });
})();
