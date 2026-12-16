import { el } from './dom.js';
import { icon } from './icons.js';

/**
 * La barra in cima a ogni pagina: "Indietro" e il percorso (Home › Clienti
 * › ...). C'e' sempre, anche arrivando da un'email, dalla home o dopo una
 * ricarica. Nomi e permessi: config/page-trail.php (window.UNO_PAGES, solo
 * le pagine che chi e' collegato puo' aprire).
 */
const PAGES = window.UNO_PAGES || {};

function parentOf(path) {
    const declared = PAGES[path] && PAGES[path].parent;
    if (declared && PAGES[declared]) return declared;
    let parent = path;
    while (parent.lastIndexOf('/') > 0) {
        parent = parent.slice(0, parent.lastIndexOf('/'));
        if (PAGES[parent]) return parent;
    }
    return null;
}

/** Le pagine sopra a questa, dalla piu' generale. */
function ancestorsOf(path) {
    const list = [];
    let parent = parentOf(path);
    while (parent && !list.includes(parent)) {
        list.unshift(parent);
        parent = parentOf(parent);
    }
    return list;
}

// Si e' arrivati qui da un'altra pagina del gestionale (non dal login, non
// ricaricando la stessa): il tasto indietro del browser ci riporta li'.
function cameFromApp() {
    if (window.history.length < 2 || !document.referrer) return false;
    try {
        const from = new URL(document.referrer);
        return from.origin === window.location.origin
            && from.pathname !== window.location.pathname
            && !/^\/(login|logout|password|area)(\/|$)/.test(from.pathname);
    } catch (e) {
        return false;
    }
}

/**
 * @param {?string} url indirizzo della schermata (null = risultato senza una sua pagina)
 * @param {boolean} hasPrevious c'e' una schermata prima in questa stessa pagina
 */
export function pageTrail(url, hasPrevious) {
    const path = url ? (url.split(/[?#]/)[0].replace(/\/+$/, '') || '/') : null;
    if (path === '/' && !hasPrevious) return null;

    const ancestors = path ? ancestorsOf(path) : [];
    // Senza una schermata prima si sale alla pagina sopra, o alla home.
    const up = ancestors[ancestors.length - 1] || '/';
    const label = [icon('chevron-left'), el('span', {}, ['Indietro'])];
    const back = hasPrevious || cameFromApp()
        ? el('button', { type: 'button', className: 'results-panel__back', title: 'Torna alla schermata precedente', onClick: () => window.history.back() }, label)
        : el('a', { className: 'results-panel__back', href: up, title: up === '/' ? 'Vai alla home' : `Vai a ${PAGES[up].label}`, ...(up === '/' ? { 'data-reload': '' } : {}) }, label);

    const steps = [];
    if (path !== '/') {
        steps.push(el('a', { href: '/', 'data-reload': '' }, ['Home']));
        ancestors.forEach((p) => steps.push(el('a', { href: p }, [PAGES[p].label])));
        if (path && PAGES[path]) steps.push(el('span', { 'aria-current': 'page' }, [PAGES[path].label]));
    }

    return el('div', { className: 'page-trail' }, [
        back,
        steps.length ? el('nav', { className: 'page-trail__path', 'aria-label': 'Percorso' }, steps) : null,
    ]);
}
