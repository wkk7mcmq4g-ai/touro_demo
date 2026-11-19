/*
 * PDF links behind the login (a[data-myat-pdf], with download="<name>.pdf"): fetch the PDF inside
 * the session and save it from memory, as PHPRunner did (it built its PDFs in the browser).
 * Android's Chrome saves a plain link by requesting it again outside the session, which saved
 * the login page as the «PDF» (2026-11-19, «Format error»). iPhones/iPads open the link as it is:
 * Safari shows the PDF itself, from the session. Any error falls back to the plain link.
 */
(() => {
    const apple = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    if (apple || !window.fetch || !window.URL || !URL.createObjectURL) return;

    document.addEventListener('click', async (event) => {
        const link = event.target.closest && event.target.closest('a[data-myat-pdf]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey) return;
        event.preventDefault();
        if (link.dataset.myatBusy) return;
        link.dataset.myatBusy = '1';
        link.style.opacity = '0.6';
        try {
            const response = await fetch(link.href, { credentials: 'same-origin' });
            if (!response.ok || !(response.headers.get('Content-Type') || '').includes('pdf')) throw new Error('not a pdf');
            const file = URL.createObjectURL(new Blob([await response.arrayBuffer()], { type: 'application/pdf' }));
            const save = document.createElement('a');
            save.href = file;
            save.download = link.getAttribute('download') || 'document.pdf';
            document.body.appendChild(save);
            save.click();
            setTimeout(() => { URL.revokeObjectURL(file); save.remove(); }, 60000);
        } catch (e) {
            window.location.href = link.href;
        } finally {
            delete link.dataset.myatBusy;
            link.style.opacity = '';
        }
    }, true);
})();
