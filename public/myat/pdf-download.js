/*
 * PDF links behind the login (a[data-myat-pdf="<name>.pdf"]: the Voucher, and the PDF files of jobs,
 * assignments and tasks; no `download` attribute, so other
 * browsers open the PDF instead of saving it): on Android, fetch the PDF inside
 * the session and save it from memory, as PHPRunner did (it built its PDFs in the browser).
 * Android's Chrome saves a plain link by requesting it again outside the session, which saved
 * the login page as the «PDF» (2026-11-19, «Format error»), and the installed app's in-app tab
 * cannot show a PDF at all (the driver had to pick «Άνοιγμα σε…» from the menu, 2026-11-24).
 * Everywhere else the link opens as it is and the browser shows the PDF itself (computers' Chrome, iPhone's Safari). Any error falls
 * back to the plain link.
 */
(() => {
    // Android only: computers and iPhones/iPads show the PDF inside the browser from the session.
    if (!/Android/i.test(navigator.userAgent) || !window.fetch || !window.URL || !URL.createObjectURL) return;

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
            save.download = link.dataset.myatPdf || 'document.pdf';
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
