{{-- The SERP Scrapper Chrome extension bridge, shared by the Keywords pages (keywords/_search-js)
     and Analyzer's "Find emails on Google" (analyzer/_google-email-search). Change the extension
     ID here, once. Include it at most once per page. --}}
<script>
    // The "SERP Scrapper by Google Sheet" extension's ID, from chrome://extensions
    // (enable Developer Mode to see it). Also add this page's origin to the
    // extension's manifest.json under "externally_connectable" -> "matches".
    // Both known IDs are tried in order (the one the manifest "key" produces, then the older one).
    const SERP_EXTENSION_IDS = ['idanhjpccgleldjpphdcbnhppkficdhh', 'dcknpnllchahljhmfjiiooigacdlckeo'];
    const SERP_EXTENSION_ID = SERP_EXTENSION_IDS[0];

    // Sends msg to the first extension ID that answers. cb(response) runs inside the final
    // attempt's callback, so chrome.runtime.lastError is still readable there.
    function extSend(msg, cb) {
        const tryId = (i) => {
            const last = i >= SERP_EXTENSION_IDS.length - 1;
            try {
                chrome.runtime.sendMessage(SERP_EXTENSION_IDS[i], msg, (response) => {
                    if (chrome.runtime.lastError && !last) { void chrome.runtime.lastError; tryId(i + 1); return; }
                    cb(response);
                });
            } catch (e) {
                if (!last) { tryId(i + 1); } else { cb(undefined); }
            }
        };
        tryId(0);
    }

</script>
