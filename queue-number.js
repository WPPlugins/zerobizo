for (const root of document.querySelectorAll('[data-zb-queue]')) {
  const kiosk = root.dataset.kiosk === 'yes';
  const number = root.querySelector('[data-zb-number]');
  const message = root.querySelector('[data-zb-feedback]');
  const issue = root.querySelector('[data-zb-issue]');
  const form = root.querySelector('[data-zb-kiosk]');
  const contact = root.querySelector('[data-zb-contact]');
  const phone = contact?.querySelector('input');
  let live = false, activeTicket = '', pending = false, attempt, poll;
  const allowedNumber = value => typeof value === 'string' && /^(?:[PD]-)?\d{1,5}$/.test(value);
  const network = () => {message.textContent = 'Forbindelse til kassen afbrudt. Nummeret kan være forældet.';};
  async function update() {
    try {
      const response = await fetch(root.dataset.status,{cache:'no-store',signal:AbortSignal.timeout(6000)});
      if (!response.ok) throw new Error();
      const state = await response.json();
      live = Boolean(kiosk ? state.digital : state.connected);
      if (contact && phone) {
        contact.hidden = !live || !state.phone;
        phone.required = !contact.hidden;
        if (contact.hidden) phone.value = '';
      }
      if (!kiosk) number.textContent = allowedNumber(state.number) ? state.number : '—';
      if (!state.active) message.textContent = 'Køen er lukket.';
      else if (!state.connected) network();
      else if (kiosk && !live) message.textContent = 'Tag et papirnummer i butikken.';
      else if (!pending) message.textContent = activeTicket ? 'Gem dit nummer, til det er din tur.' : '';
    } catch {live = false;network();}
    finally {
      if (issue) issue.disabled = !live || pending;
      poll = setTimeout(update,5000);
    }
  }
  if (form) form.onsubmit = async event => {
    event.preventDefault();
    if (!live || pending || !globalThis.crypto?.randomUUID) return;
    if (activeTicket && !window.confirm('Vil du tage endnu et nummer?')) return;
    pending = issue.disabled = true;
    attempt ??= crypto.randomUUID();
    try {
      const reply = await fetch(root.dataset.ticket,{method:'POST',headers:{'Content-Type':'application/json'},
        cache:'no-store',signal:AbortSignal.timeout(6000),body:JSON.stringify({requestId:attempt,...(!contact.hidden ? {phone:phone.value} : {})})});
      if (!reply.ok) {
        const problem = await reply.json().catch(() => null);
        message.textContent = problem?.code === 'zb_queue_phone' ? 'Indtast et dansk telefonnummer på 8 cifre.' :
          reply.status === 429 ? 'Vent et øjeblik, eller tag et papirnummer.' : 'Prøv igen, eller tag et papirnummer.';
        return;
      }
      const result = await reply.json();
      if (!allowedNumber(result.number)) throw new Error();
      activeTicket = number.textContent = result.number;
      phone.value = '';
      message.textContent = 'Gem dit nummer, til det er din tur.';
      attempt = undefined;
    } catch {message.textContent = 'Nummeret blev ikke vist. Prøv igen.';}
    finally {pending = false;issue.disabled = !live;}
  };
  window.addEventListener('pagehide',() => clearTimeout(poll));
  void update();
}
