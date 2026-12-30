// Plain JavaScript, so nothing has to be built. A module may as well bring the output of Vite with Vue or React.
const TEXTS = {
    en: {
        servers: 'Servers',
        none: 'You see no servers.',
        partial: 'Only the first 2,000 servers are counted.',
        note: 'Shared note',
        save: 'Save',
        saved: 'Note saved.',
        failed: 'The request failed.',
    },
    tr: {
        servers: 'Sunucular',
        none: 'Görebildiğiniz bir sunucu yok.',
        partial: 'Yalnızca ilk 2.000 sunucu sayıldı.',
        note: 'Ortak not',
        save: 'Kaydet',
        saved: 'Not kaydedildi.',
        failed: 'İstek başarısız oldu.',
    },
};

const { locale, user } = await proxmotion.ready;
const text = TEXTS[locale] ?? TEXTS.en;
const app = document.getElementById('app');

/** Text always goes through textContent, never through innerHTML. */
function add(parent, tag, content = '') {
    const element = document.createElement(tag);
    element.textContent = content;
    parent.append(element);

    return element;
}

try {
    const { status, data } = await proxmotion.request('GET', '/summary');
    if (status !== 200) {
        throw new Error(text.failed);
    }

    add(app, 'h2', text.servers);
    const states = Object.entries(data.states);
    if (states.length === 0) {
        add(app, 'p', text.none);
    } else {
        const list = add(app, 'dl');
        for (const [state, count] of states) {
            const row = add(list, 'div');
            add(row, 'dt', state);
            add(row, 'dd', String(count));
        }
    }
    if (!data.complete) {
        add(app, 'p', text.partial);
    }

    const form = add(app, 'form');
    const label = add(form, 'label', text.note);
    const note = add(label, 'textarea');
    note.maxLength = 500;
    note.rows = 4;
    note.value = data.note;
    note.readOnly = !user.act;
    // The panel refuses the route as well; this only hides a button that could not work.
    if (user.act) {
        const save = add(form, 'button', text.save);
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            save.disabled = true;
            try {
                const answer = await proxmotion.request('PUT', '/note', {
                    note: note.value,
                });
                if (answer.status !== 200) {
                    throw new Error(text.failed);
                }
                proxmotion.toast('success', text.saved);
            } catch (error) {
                proxmotion.toast('error', error.message);
            } finally {
                save.disabled = false;
            }
        });
    }
} catch (error) {
    add(app, 'p', error.message);
}
