const { page, locale } = await window.proxmotion.ready;
const root = document.getElementById('app');
const missing = locale === 'tr' ? 'Sunucu kullanılamıyor.' : 'Server unavailable.';
root.textContent = missing;
if (page.resource?.type === 'server') {
    const report = await window.proxmotion.request('GET', '/status/' + page.resource.uuid);
    if (report.status === 200) root.textContent = report.data.status;
}
