for (const feed of document.querySelectorAll('[data-zbs-feed]')) {
    const root = feed.closest('.zb-support-box');
    let running = false;
    let seen;
    const refresh = async () => {
        if (document.hidden || running) return;
        running = true;
        try {
            const response = await fetch(feed.dataset.url,{
                headers:{'X-Zerobizo-Support':feed.dataset.key}, credentials:'same-origin', cache:'no-store',
            });
            if (!response.ok) return;
            const data = await response.json();
            if (!Array.isArray(data.messages) || !['new','waiting','closed'].includes(data.status)) return;
            const revision = JSON.stringify([data.status,data.messages.map(message => message.id)]);
            if (revision === seen) return;
            seen = revision;
            const messages = data.messages.map(message => {
                const wrapper = document.createElement('li');
                const name = document.createElement('strong');
                const body = document.createElement('p');
                name.textContent = message.from === 'staff' ? feed.dataset.staff : feed.dataset.customer;
                body.textContent = message.text;
                wrapper.append(name,body);
                return wrapper;
            });
            feed.replaceChildren(...messages);
            root.querySelector('[data-zbs-status]').textContent = feed.dataset[data.status];
            const form = root.querySelector('form');
            if (form) form.hidden = data.status === 'closed';
        } catch {
            // While offline, keep the already rendered conversation available.
        } finally { running = false; }
    };
    window.setInterval(refresh,15000);
    document.addEventListener('visibilitychange',refresh);
}
