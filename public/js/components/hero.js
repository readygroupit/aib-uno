import { el } from '../dom.js';
import { closeDrawer, isDrawerUrl, openDrawer } from '../drawer.js';
import { ensurePageHelp } from '../page-help.js';
import { pageTrail } from '../page-trail.js';
import { icon } from '../icons.js';
import { mountComponents } from './registry.js';
import { personAvatar } from '../avatars.js';
import { attachDictation } from '../speech.js';
import { openGuide, onSetupChange, setupIsPending } from '../onboarding.js';
import { homeGreeting, homeShortLine, HOME_SUGGESTIONS } from '../greetings.js';

// Stesso pattern di data-table.js (closeAllActionMenus): un solo listener
// a livello di documento invece che uno per menu, cosi' aprirne uno chiude
// sempre gli altri e un click ovunque fuori lo richiude.
function closeProfileMenu() {
    document.querySelectorAll('.hero__profile-menu.is-open').forEach((menu) => {
        menu.classList.remove('is-open');
    });
}

document.addEventListener('click', closeProfileMenu);

// Cronologia della CONVERSAZIONE mandata a Claude/ai tool locali - diversa
// da window.history (l'API del browser, usata sotto per il tasto indietro
// vero): nome scelto apposta per non fare ombra a quella globale.
let conversationHistory = [];

// Storico di CIO' CHE E' STATO MOSTRATO su questa pagina (diverso dalla
// conversationHistory sopra): ogni nuovo invio sostituisce il risultato in
// vista, non lo affianca al precedente. L'indice 0 e' sempre il contenuto
// REALE della pagina su cui ci si trova (quello che il server ha
// renderizzato, prompt: null - non e' stato "chiesto" con un messaggio) -
// da li' in poi ogni voce e' un risultato del prompt, con la propria
// bolla di risposta e gli eventuali suggerimenti di follow-up (vedi
// PromptConversationalInterface lato server). Se si torna indietro e poi
// si invia qualcosa di nuovo, gli eventuali risultati "futuri" oltre il
// punto in cui ci si trova vengono scartati, come la cronologia di un
// browser. Limitato per non crescere senza fine in una sessione lunga.
let resultsHistory = [];
let resultsHistoryIndex = -1;
const MAX_RESULTS_HISTORY = 20;

// Riempiti da mountPromptShell() - un solo prompt per pagina, stato
// modulo invece che richiedere di passare questi riferimenti ovunque.
let resultsPanel = null;
let messagesEl = null;
// Primo messaggio dell'assistente sulla home (vedi greetings.js): scelto
// una volta per caricamento, resta finche' non si scrive qualcosa.
let homeGreetingText = null;
// Ogni risultato e' anche una voce della cronologia del browser
// (history.state.unoEntry = id della voce): il tasto indietro del browser
// torna alla schermata precedente, non alla pagina caricata prima.
let nextEntryId = 1;
// Sale a ogni salvataggio (form, azioni con un clic): una schermata dello
// storico mostrata prima di un salvataggio puo' essere vecchia (es. la
// lista clienti vuota, poi si crea un cliente e si torna indietro) - quando
// ci si torna si ricarica dal suo indirizzo.
let dataVersion = 0;

// Tipi di entita' (es. 'user') presenti nei componenti appena mostrati -
// non le righe, solo il tipo: serve a dire a Claude "l'operatore ha
// davanti questo" quando manda il prossimo messaggio (vedi 'context' in
// submitPrompt), cosi' un riferimento ambiguo come un nome proprio si puo'
// risolvere sul contesto invece di restare indovinato. La ricerca vera e
// propria (su tutta la tabella, non solo le righe visibili di una pagina
// paginata) resta comunque compito del singolo tool - qui c'e' solo il
// tipo, mai i dati.
function extractEntities(components) {
    const entities = new Set();
    (components || []).forEach((component) => {
        if (component && component.entity) {
            entities.add(component.entity);
        }
    });
    return Array.from(entities);
}

// Url della PAGINA VERA a cui corrisponde il risultato, se esiste (es.
// '/utenti') - non tutti i risultati ne hanno una (es. il catalogo
// package non ha ancora una sua route): in quel caso resta un risultato
// mostrato sul posto, senza toccare la barra degli indirizzi.
function extractUrl(components) {
    const withUrl = (components || []).find((c) => c && c.url);
    return withUrl ? withUrl.url : null;
}

// Box in vetro dei risultati, creato una volta e riusato - cercato per
// classe dentro root invece che per posizione, cosi' l'ordine con cui
// viene creato la prima volta non conta (conta solo la grid-area
// assegnata in CSS quando la sidebar e' attiva, vedi hero.css).
function getOrCreatePanel(root, className) {
    let panel = root.querySelector(':scope > .' + className);
    if (!panel) {
        panel = el('div', { className });
        root.appendChild(panel);
    }
    return panel;
}

function renderResultsEntry(panel, entry) {
    panel.textContent = '';
    if (!entry) return;

    // "Indietro" e il percorso, su ogni pagina (anche quella aperta per prima).
    const trail = pageTrail(entry.url || null, resultsHistoryIndex > 0);
    if (trail) panel.appendChild(trail);

    mountComponents(panel, entry.components);
    // "Come funziona questa pagina": lo stesso pulsante su ogni pagina.
    ensurePageHelp();
}

// Bolla di risposta lato assistente: avatar (il logo quadrato vero
// dell'app, non un personaggio inventato - "mascotte" resta un modo di
// dire, non un asset a se') + testo. Usata sia per le risposte vere sia
// per notifiche di sistema brevi (es. "non c'e' un risultato precedente"),
// stesso linguaggio visivo invece di un'area di testo separata sotto
// l'input.
function renderAssistantBubble(text) {
    return el('div', { className: 'hero__bubble-row' }, [
        el('img', { src: window.UNO_LOGO_SQUARE, alt: '', className: 'hero__mascot' }),
        el('div', { className: 'hero__bubble hero__bubble--assistant' }, [text]),
    ]);
}

function renderUserBubble(text, active, onClick) {
    return el(
        'button',
        {
            type: 'button',
            className: 'hero__bubble hero__bubble--user' + (active ? ' hero__bubble--active' : ''),
            onClick: onClick || null,
        },
        [text]
    );
}

// Chip "prova a chiedere": domande di follow-up dichiarate dal tool
// stesso (PromptConversationalInterface::followUpSuggestions()), non
// generate da Claude a ogni risposta (costerebbe una chiamata anche per
// un match locale gratuito). Cliccarne una la esegue davvero come nuovo
// prompt (window.unoSubmitPrompt, gia' usato dal wizard).
function renderSuggestions(suggestions) {
    return el('div', { className: 'hero__suggestions' }, [
        el('span', { className: 'hero__suggestions-label' }, ['Prova a chiedere']),
        ...suggestions.map((text) =>
            el(
                'button',
                {
                    type: 'button',
                    className: 'hero__suggestion-chip',
                    onClick: () => window.unoSubmitPrompt(text),
                },
                [icon('sparkle'), text]
            )
        ),
    ]);
}

// Transcript completo: ogni voce di resultsHistory con un prompt (l'indice
// 0, il contenuto reale della pagina, non ne ha - non e' stato "chiesto")
// diventa una bolla utente cliccabile (richiama quel risultato, stessa
// funzione di goToIndex) seguita dalla bolla assistente con la sua
// risposta, se ne ha una. I suggerimenti di follow-up compaiono solo
// sotto lo scambio ATTUALMENTE in vista, non sotto ognuno - altrimenti
// una conversazione lunga si riempirebbe di chip ripetute.
function renderTranscript(container) {
    container.textContent = '';

    if (homeGreetingText && !resultsHistory.some((entry) => entry.prompt)) {
        container.appendChild(renderAssistantBubble(homeGreetingText));
        container.appendChild(renderSuggestions(HOME_SUGGESTIONS));
    }

    resultsHistory.forEach((entry, index) => {
        if (!entry.prompt) return;

        container.appendChild(renderUserBubble(entry.prompt, index === resultsHistoryIndex, () => goToIndex(index)));
        if (entry.reply) {
            container.appendChild(renderAssistantBubble(entry.reply));
        }
    });

    const current = resultsHistory[resultsHistoryIndex];
    if (current && current.suggestions && current.suggestions.length) {
        container.appendChild(renderSuggestions(current.suggestions));
    }

    container.scrollTop = container.scrollHeight;
}

// Punto unico per "vai a questo risultato dello storico" - usato dal
// pulsante "Risultato precedente", dalle bolle utente cliccabili, e da
// popstate (tasto indietro/avanti del browser). Aggiorna anche la barra
// degli indirizzi se il risultato corrisponde a una pagina vera e non ci
// siamo gia' (evita un pushState ridondante quando si arriva qui perche'
// il browser ha GIA' cambiato l'url, es. da popstate).
function goToIndex(index) {
    if (index < 0 || index >= resultsHistory.length) return;
    rememberScroll();
    resultsHistoryIndex = index;
    const entry = resultsHistory[index];
    showEntry(entry);
    renderTranscript(messagesEl);
    window.history.pushState({ unoEntry: entry.id }, '', entry.url || window.location.pathname);
}

// Da computer scorre il pannello dei risultati, su tablet e telefono la
// pagina intera (hero.css): si ricordano tutti e due, cosi' tornando a un
// elenco lungo ci si ritrova dove si era.
function rememberScroll() {
    const entry = resultsHistory[resultsHistoryIndex];
    if (entry) entry.scroll = { panel: resultsPanel.scrollTop, page: window.scrollY };
}

function restoreScroll(entry) {
    const scroll = entry.scroll || { panel: 0, page: 0 };
    const apply = () => {
        resultsPanel.scrollTop = scroll.panel;
        window.scrollTo(0, scroll.page);
    };
    apply();
    // Con il tasto indietro il browser rimette una sua posizione, presa
    // quando la pagina era gia' cambiata: la nostra viene dopo.
    requestAnimationFrame(apply);
}

// Una schermata nuova si legge dall'inizio, anche se si era in fondo a un elenco.
function scrollToStart() {
    resultsPanel.scrollTop = 0;
    const top = resultsPanel.getBoundingClientRect().top;
    // Sotto la fascia "Modalita' prova", se c'e'.
    const margin = document.querySelector('.test-banner') ? 40 : 12;
    if (top < 0) window.scrollTo(0, window.scrollY + top - margin);
}

// Una schermata gia' vista: subito la copia in memoria, poi, se nel
// frattempo si e' salvato qualcosa, quella aggiornata dal server.
function showEntry(entry) {
    renderResultsEntry(resultsPanel, entry);
    restoreScroll(entry);
    if (!entry.url || (entry.version ?? 0) >= dataVersion) return;

    const version = dataVersion;
    fetch(entry.url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then((res) => ((res.headers.get('content-type') || '').includes('json') ? res.json() : null))
        .then((data) => {
            if (!data || !data.components || !data.components.length) return;
            entry.components = data.components;
            entry.entities = extractEntities(data.components);
            entry.version = version;
            if (resultsHistory[resultsHistoryIndex] === entry) {
                const scroll = resultsPanel.scrollTop;
                renderResultsEntry(resultsPanel, entry);
                resultsPanel.scrollTop = scroll;
            }
        })
        .catch(() => {});
}

// Nuova schermata nello storico (risposta del prompt o link aperto dentro
// i risultati): la mostra e la aggiunge alla cronologia del browser.
function pushEntry(entry) {
    rememberScroll();
    entry.id = nextEntryId++;
    entry.version = dataVersion;
    resultsHistory = resultsHistory.slice(0, resultsHistoryIndex + 1);
    resultsHistory.push(entry);
    if (resultsHistory.length > MAX_RESULTS_HISTORY) {
        resultsHistory.shift();
    }
    resultsHistoryIndex = resultsHistory.length - 1;
    renderResultsEntry(resultsPanel, entry);
    scrollToStart();
    renderTranscript(messagesEl);
    window.history.pushState({ unoEntry: entry.id }, '', entry.url || window.location.pathname);
}

// Link dentro i risultati (riquadri, righe, "Apri"...): niente ricarica
// della pagina, il dettaglio si apre nel pannello come una nuova schermata.
// Se la pagina non risponde a componenti (form classici, login...), si va
// li' normalmente.
/**
 * Apre un indirizzo nel pannello dei risultati, come un link (es. dopo
 * "Prepara fattura"). Con exchange (prompt, reply, suggestions, notice) la
 * schermata e' la risposta a una richiesta in chat (es. "nuovo
 * appuntamento per Fabrizio": il form di inserimento gia' compilato).
 */
export function openInPanel(href, exchange = {}) {
    resultsPanel.classList.add('is-loading');
    fetch(href, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then((res) => {
            if (!(res.headers.get('content-type') || '').includes('json')) throw new Error('not json');
            return res.json();
        })
        .then((data) => {
            resultsPanel.classList.remove('is-loading');
            if (!data.components || !data.components.length) {
                window.location.assign(href);
                return;
            }
            const notice = exchange.notice ? [{ type: 'notice', tone: 'warning', text: exchange.notice }] : [];
            pushEntry({
                prompt: exchange.prompt || null,
                reply: exchange.reply || '',
                suggestions: exchange.suggestions || [],
                components: [...notice, ...data.components],
                entities: extractEntities(data.components),
                url: extractUrl(data.components) || href,
            });
        })
        .catch(() => window.location.assign(href));
}

function interceptResultLinks(panel) {
    panel.addEventListener('click', (e) => {
        const link = e.target.closest('a[href]');
        if (!link || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        if ((link.target && link.target !== '_self') || link.hasAttribute('download') || 'reload' in link.dataset) return;
        const url = new URL(link.href, window.location.href);
        if (url.origin !== window.location.origin || url.pathname === '/logout' || url.hash && url.pathname === window.location.pathname) return;
        e.preventDefault();
        // Gli elementi "figli" (righe, fasi, referenti...) nel pannello laterale.
        if (isDrawerUrl(url.pathname, url.search)) {
            openDrawer(url.pathname + url.search, link);
            return;
        }
        openInPanel(url.pathname + url.search);
    });
}

/**
 * Aggiorna il risultato ATTUALMENTE in vista senza spostarsi nello
 * storico - usato da form.js dopo un submit: nel caso comune (salvataggio
 * di un contatto gia' esistente) siamo gia' sull'url giusto (es.
 * /utenti/1), e' solo il contenuto che va rinfrescato. Se pero' l'url del
 * risultato e' CAMBIATO (es. creazione: il form era su /contatti/nuovo,
 * la risposta descrive il contatto appena creato su /contatti/7), la
 * barra degli indirizzi deve seguirlo - stesso motivo di submitPrompt()
 * qui sotto, un url diverso e' una pagina diversa anche se non c'e'
 * stato un giro pagina vero.
 */
export function refreshCurrentEntry(components) {
    if (resultsHistoryIndex < 0 || !resultsHistory[resultsHistoryIndex]) return;
    dataVersion++;
    const url = extractUrl(components) || resultsHistory[resultsHistoryIndex].url;
    resultsHistory[resultsHistoryIndex] = {
        ...resultsHistory[resultsHistoryIndex],
        components,
        entities: extractEntities(components),
        url,
        version: dataVersion,
    };
    // Stessa schermata aggiornata (es. contatto appena creato su un url
    // nuovo): si sostituisce la voce di cronologia, non se ne aggiunge una.
    if (url && window.location.pathname !== url) {
        window.history.replaceState({ unoEntry: resultsHistory[resultsHistoryIndex].id }, '', url);
    }
    renderResultsEntry(resultsPanel, resultsHistory[resultsHistoryIndex]);
    // Un esito in cima (es. "Servizio creato") va visto subito.
    if (components[0]?.type === 'notice') {
        resultsPanel.scrollTop = 0;
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }
}

// Attesa lunga (es. l'analisi libera, 20-30 secondi): dopo un attimo il
// "..." diventa una frase che cambia, cosi' si capisce che sta lavorando.
const WAITING_LINES = [
    'Sto leggendo i dati...',
    'Incrocio le informazioni...',
    'Preparo numeri e grafici...',
    'Scelgo come mostrartelo...',
    'Ultimi ritocchi alla pagina...',
];

function startWaiting(bubbleRow) {
    const bubble = bubbleRow.querySelector('.hero__bubble');
    let index = 0;
    let interval = null;
    const timeout = setTimeout(() => {
        bubble.textContent = WAITING_LINES[0];
        bubble.classList.add('hero__bubble--waiting');
        interval = setInterval(() => {
            index = Math.min(index + 1, WAITING_LINES.length - 1);
            bubble.textContent = WAITING_LINES[index];
        }, 4000);
    }, 2500);

    return () => { clearTimeout(timeout); clearInterval(interval); };
}

/** tool: nome di una capacita' da eseguire direttamente (le voci del menu), senza passare dall'IA. */
function submitPrompt(wrapEl, text, tool = null) {
    if (!text || !text.trim()) return;

    wrapEl.classList.add('hero-wrap--top');
    wrapEl.parentElement.classList.add('has-history');

    // Bolla utente subito + un "..." lato assistente mentre si aspetta,
    // appesi direttamente al transcript gia' stabile (non ancora dentro
    // resultsHistory: se la richiesta fallisce non deve restare un
    // risultato fantasma navigabile, vedi il .catch() piu' sotto).
    renderTranscript(messagesEl);
    messagesEl.appendChild(renderUserBubble(text, true));
    const waitingRow = renderAssistantBubble('...');
    messagesEl.appendChild(waitingRow);
    messagesEl.scrollTop = messagesEl.scrollHeight;
    const stopWaiting = startWaiting(waitingRow);

    // Entita' del risultato ATTUALMENTE in vista (che coincide con
    // l'ultimo inviato solo se non si e' tornati indietro nello storico)
    // - e' quello che l'operatore ha davanti in questo momento, quindi e'
    // quello il contesto giusto da mandare, non necessariamente l'ultima
    // richiesta.
    const activeEntry = resultsHistoryIndex >= 0 ? resultsHistory[resultsHistoryIndex] : null;
    const context = { entities: activeEntry ? activeEntry.entities : [] };

    fetch('/prompt', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            // Corpo JSON, non un <form>: niente campo '_csrf' possibile
            // qui, il token viaggia in un header (vedi window.UNO_CSRF in
            // layout.phtml e Request::csrfHeader() lato server).
            'X-CSRF-Token': window.UNO_CSRF || '',
        },
        body: JSON.stringify({ message: text, history: conversationHistory, context, tool }),
    })
        .then((res) => { stopWaiting(); return res.json(); })
        .then((data) => {
            conversationHistory = data.history || conversationHistory;

            // La risposta e' una pagina vera (es. il form di inserimento
            // gia' compilato): la si apre come un link.
            const open = (data.components || []).find((c) => c && c.type === 'open');
            if (open) {
                openInPanel(open.href, { prompt: text, reply: data.reply || '', suggestions: data.suggestions || [], notice: open.notice });
                return;
            }

            if (data.components && data.components.length) {
                const url = extractUrl(data.components);

                pushEntry({
                    prompt: text,
                    reply: data.reply || '',
                    suggestions: data.suggestions || [],
                    components: data.components,
                    entities: extractEntities(data.components),
                    url,
                });
            } else {
                // Nessun componente (domanda di chiarimento, permesso
                // negato, richiesta non capita): niente nuovo "posto" da
                // visitare, il pannello risultati resta quello di prima -
                // solo la bolla di risposta, sostituendo il "..." appeso
                // sopra.
                renderTranscript(messagesEl);
                messagesEl.appendChild(renderUserBubble(text, true));
                messagesEl.appendChild(renderAssistantBubble(data.reply || '...'));
                if (data.suggestions && data.suggestions.length) {
                    messagesEl.appendChild(renderSuggestions(data.suggestions));
                }
                messagesEl.scrollTop = messagesEl.scrollHeight;
            }
        })
        .catch(() => {
            stopWaiting();
            renderTranscript(messagesEl);
            messagesEl.appendChild(renderUserBubble(text, true));
            messagesEl.appendChild(
                renderAssistantBubble("Non sono riuscito a contattare il server. Controlla la connessione e riprova.")
            );
            messagesEl.scrollTop = messagesEl.scrollHeight;
        });
}

/**
 * Costruisce e monta il prompt (una volta per pagina) dentro root
 * (#page-root). initialComponents e' cio' che il server ha gia'
 * renderizzato per QUESTA pagina (es. la lista utenti su /utenti) -
 * diventa l'ingresso 0 dello storico risultati, cosi' il prompt mostra
 * sempre "quello che c'e' davvero" prima di qualunque richiesta, invece
 * di partire vuoto ogni volta che non si e' sulla home.
 */
export function mountPromptShell(root, initialComponents) {
    const input = el('textarea', {
        className: 'hero__input',
        placeholder: 'Cosa vuoi fare?',
        rows: 2,
    });
    const attachmentsEl = el('div', { className: 'hero__attachments' });
    messagesEl = el('div', { className: 'hero__messages' });

    // Solo l'affordance: la selezione file non viene ancora inviata al
    // server (/prompt accetta solo {message, history} oggi) - andra'
    // collegata quando esistera' una capacita' reale che consuma file
    // (es. "carica questo documento sulla pratica X").
    let attachedFiles = [];

    function renderAttachments() {
        attachmentsEl.textContent = '';
        attachedFiles.forEach((file, index) => {
            attachmentsEl.appendChild(
                el('span', { className: 'hero__attachment-chip' }, [
                    file.name,
                    el(
                        'button',
                        {
                            type: 'button',
                            className: 'hero__attachment-remove',
                            onClick: () => {
                                attachedFiles.splice(index, 1);
                                renderAttachments();
                            },
                        },
                        ['×']
                    ),
                ])
            );
        });
    }

    const fileInput = el('input', {
        type: 'file',
        multiple: true,
        style: 'display:none',
        onChange: (e) => {
            attachedFiles.push(...e.target.files);
            renderAttachments();
            fileInput.value = '';
        },
    });

    // Riassegnate piu' sotto da attachDictation() - cosi' send() puo'
    // sempre spegnere il microfono e azzerare il suo stato, qualunque sia
    // stato il modo in cui e' partito l'invio (pulsante, Invio da
    // tastiera, o parola vocale).
    let stopMic = () => {};
    let resetSpeechState = () => {};

    const send = (tool = null) => {
        const text = input.value;

        // Comando locale, mai mandato al server: torna al risultato
        // precedente dello storico, come cliccare "Risultato precedente"
        // - la parola d'ordine vocale "esegui" scatta comunque (es.
        // "indietro esegui" a voce), lo stesso meccanismo di qualunque
        // altro comando.
        if (text.trim().toLowerCase() === 'indietro') {
            stopMic();
            resetSpeechState();
            if (resultsHistoryIndex > 0) {
                goToIndex(resultsHistoryIndex - 1);
            } else {
                renderTranscript(messagesEl);
                messagesEl.appendChild(renderAssistantBubble("Non c'e' un risultato precedente."));
                messagesEl.scrollTop = messagesEl.scrollHeight;
            }
            input.value = '';
            input.focus();
            return;
        }

        stopMic();
        resetSpeechState();
        submitPrompt(wrap, text, tool);
        input.value = '';
        attachedFiles = [];
        renderAttachments();
        // Il pulsante "Esegui" ruba il focus al click - lo riportiamo sulla
        // casella cosi' si puo' scrivere subito il prossimo messaggio.
        input.focus();
    };

    const attachButton = el(
        'button',
        { type: 'button', className: 'hero__icon-btn', title: 'Allega file', onClick: () => fileInput.click() },
        [icon('plus')]
    );

    // Entita' del risultato ATTUALMENTE in vista - riusata sia dalla voce
    // "Cosa posso fare?" del menu profilo sia dal contesto mandato a
    // /prompt in submitPrompt(), stesso identico ragionamento: il wizard
    // deve sapere di quale campo/entita' spiegare senza che l'operatore
    // lo debba specificare.
    const activeEntities = () => {
        const activeEntry = resultsHistoryIndex >= 0 ? resultsHistory[resultsHistoryIndex] : null;
        return activeEntry && activeEntry.entities.length ? activeEntry.entities[0] : null;
    };

    // Casa e menu: le due destinazioni "di sempre" che mancavano (segnalato
    // dall'utente - nessun modo rapido di tornare alla home o al menu).
    // Passano dal prompt (window.unoSubmitPrompt) invece che da un <a
    // href> per restare nel meccanismo SPA esistente - un link vero
    // ricaricherebbe tutto perdendo lo storico dei risultati.
    const homeButton = el(
        'button',
        { type: 'button', className: 'hero__icon-btn', title: 'Vai alla home', onClick: () => (window.UNO_DASHBOARD_HOME ? window.unoSubmitPrompt('home') : window.location.assign('/')) },
        [icon('home')]
    );
    const menuButton = el(
        'button',
        { type: 'button', className: 'hero__icon-btn', title: 'Mostra il menu', onClick: () => window.unoSubmitPrompt('menu') },
        [icon('grid')]
    );

    // Unico punto di tutta l'app dove si arriva al proprio profilo, al
    // wizard o al logout. Il wizard era prima un'icona a se' nella
    // toolbar - spostato qui perche' non serve subito disponibile come
    // casa/menu (segnalato dall'utente): e' un aiuto da consultare
    // all'occorrenza, sta bene un click in piu' di distanza.
    // Chi e' collegato, in cima al menu invece che come box a se' in
    // testa alla home (segnalato dall'utente: duplicava la stessa
    // informazione in due punti diversi) - window.UNO_USER e' null sulle
    // pagine non autenticate, ma il pulsante profilo (quindi questo menu)
    // esiste solo dopo il login, quindi qui e' sempre valorizzato.
    const profileMenuChildren = [];
    if (window.UNO_USER) {
        profileMenuChildren.push(
            el('div', { className: 'hero__profile-identity' }, [
                window.UNO_USER.avatar
                    ? personAvatar({ avatar: window.UNO_USER.avatar, initials: window.UNO_USER.initials }, 40)
                    : el('span', { className: 'hero__profile-identity-avatar' }, [window.UNO_USER.initials || '']),
                el('div', { className: 'hero__profile-identity-text' }, [
                    el('span', { className: 'hero__profile-identity-name' }, [window.UNO_USER.name || '']),
                    el('span', { className: 'hero__profile-identity-role' }, [window.UNO_USER.role || '']),
                ]),
            ]),
            el('div', { className: 'hero__profile-menu-divider' })
        );
    }
    profileMenuChildren.push(
        el(
            'button',
            {
                type: 'button',
                className: 'hero__profile-menu-item',
                onClick: () => { closeProfileMenu(); window.unoSubmitPrompt('aiuto'); },
            },
            [icon('help'), 'Guida']
        ),
        el('a', { className: 'hero__profile-menu-item', href: '/profilo' }, [icon('user'), 'Il mio profilo']),
        el('a', { className: 'hero__profile-menu-item', href: '/logout' }, [
            icon('arrow-right-from-bracket'),
            'Esci',
        ])
    );

    const profileMenu = el('div', { className: 'hero__profile-menu' }, profileMenuChildren);

    const profileButton = el(
        'button',
        {
            type: 'button',
            className: 'hero__icon-btn',
            title: 'Profilo',
            onClick: (e) => {
                e.stopPropagation();
                const wasOpen = profileMenu.classList.contains('is-open');
                closeProfileMenu();
                if (!wasOpen) {
                    profileMenu.classList.add('is-open');
                }
            },
        },
        [window.UNO_USER && window.UNO_USER.avatar ? personAvatar({ avatar: window.UNO_USER.avatar, initials: window.UNO_USER.initials }, 26) : icon('user')]
    );

    // "Esegui": nascosto per ora (segnalato dall'utente - Invio da
    // tastiera basta, e' quello che usa quasi tutti), non eliminato -
    // resta costruito e agganciato a send() cosi' un giorno il solo
    // .hero__toolbar-execute in hero.css (display:none) va tolto per
    // farlo ricomparire, senza dover rimettere in piedi questo pezzo.
    const executeButton = el(
        'button',
        { type: 'button', className: 'btn btn--primary hero__toolbar-execute', onClick: () => send() },
        ['Esegui']
    );

    // Casa/menu/profilo raggruppati a sinistra (identita' e navigazione),
    // allega/microfono a destra (azioni sull'input) - disposizione chiesta
    // dall'utente al posto del vecchio ordine con un solo spacer a caso.
    // Riquadro rosso: compare solo se c'e' ancora qualcosa di obbligatorio
    // da configurare (vedi onboarding.js) e riapre la Guida sulla scheda
    // "Cosa manca ancora".
    const setupAlertButton = el(
        'button',
        {
            type: 'button',
            className: 'hero__icon-btn hero__icon-btn--alert',
            title: 'Configurazione da completare',
            hidden: '',
            onClick: () => openGuide({ tab: 'missing' }),
        },
        [icon('circle-exclamation')]
    );
    onSetupChange((state) => { setupAlertButton.hidden = !setupIsPending(state); });

    // Avvisi ai colleghi (pacchetto notifications): il numero dei non
    // letti arriva da /avvisi/conteggio, non dal layout - nessuna query in
    // piu' su ogni pagina per chi non ne ha.
    const noticeBadge = el('span', { className: 'hero__badge', hidden: '' }, ['']);
    const noticeButton = window.UNO_NOTIFICATIONS
        ? el('a', { className: 'hero__icon-btn hero__icon-btn--badge', href: '/avvisi', title: 'Avvisi' }, [icon('bell'), noticeBadge])
        : null;
    if (noticeButton) {
        fetch('/avvisi/conteggio', { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : null))
            .then((d) => {
                if (d && d.unread > 0) {
                    noticeBadge.textContent = d.unread > 99 ? '99+' : String(d.unread);
                    noticeBadge.hidden = false;
                    noticeButton.title = d.unread === 1 ? '1 avviso nuovo' : `${d.unread} avvisi nuovi`;
                }
            })
            .catch(() => {});
    }

    const toolbar = el('div', { className: 'hero__toolbar' }, [
        homeButton,
        menuButton,
        el('div', { className: 'hero__profile-dropdown' }, [profileButton, profileMenu]),
        noticeButton,
        setupAlertButton,
        el('div', { className: 'hero__toolbar-spacer' }),
        executeButton,
        attachButton,
    ]);

    const dictation = attachDictation(input, send);
    stopMic = dictation.stopMic;
    resetSpeechState = dictation.resetSpeechState;
    if (dictation.micButton) {
        // Ultimo della toolbar, subito dopo allega - stesso cluster
        // "azioni sull'input" a destra.
        toolbar.appendChild(dictation.micButton);
    }

    // Niente piu' logo in linea con la casella (segnalato dall'utente):
    // il logo ormai fa gia' da avatar dell'assistente nel transcript
    // (vedi renderAssistantBubble/.hero__mascot) - ripeterlo anche qui
    // era ridondante.
    const inputRow = el('div', { className: 'hero__input-row' }, [input]);

    const card = el('section', { className: 'card hero__card' }, [
        messagesEl,
        attachmentsEl,
        inputRow,
        toolbar,
        fileInput,
    ]);

    // Logo grande + saluto, visibili solo nello stato iniziale centrato
    // della home vuota (nascosti via CSS quando .hero-wrap--top).
    const logoBig = el('img', { src: window.UNO_LOGO, alt: 'Uno', className: 'hero__logo hero__logo--big' });
    const greeting = el('div', { className: 'hero__greeting' }, [
        // "Ciao Fabrizio, sono Uno": il nome di chi e' collegato, se lo sappiamo.
        el('p', { className: 'hero__greeting-line1' }, [window.UNO_USER?.firstName ? `Ciao ${window.UNO_USER.firstName}, sono Uno` : 'Ciao, sono Uno']),
        el('p', { className: 'hero__greeting-line2' }, [homeShortLine()]),
    ]);
    const intro = el('div', { className: 'hero__intro' }, [logoBig, greeting]);

    // Il logo dell'azienda (BrandingService) in cima, e in fondo chi ha
    // fatto il servizio: sulla home centrata il credito sta in fondo alla
    // pagina, con la chat a sinistra in fondo alla colonna (hero.css).
    const brandInfo = window.UNO_BRAND || {};
    // Due posti: sulla home centrata piccolo sotto la casella, con la chat
    // in colonna in alto a sinistra (hero.css mostra quello giusto).
    const brandLink = (place) => (brandInfo.logo
        ? el('a', { className: `hero__brand hero__brand--${place}`, href: '/', title: brandInfo.name || '' }, [el('img', { src: brandInfo.logo, alt: brandInfo.name || 'Logo' })])
        : null);
    const credit = el('p', { className: 'app-credit' }, [
        `© ${new Date().getFullYear()} `,
        el('a', { href: 'https://aibrains.it', target: '_blank', rel: 'noopener' }, ['AI Brains']),
    ]);

    const wrap = el('div', { className: 'hero-wrap' }, [brandLink('top'), intro, card, brandLink('home'), credit]);

    input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            send();
        }
    });

    window.unoSubmitPrompt = (text, tool = null) => {
        input.value = text;
        send(tool);
    };

    // Ordine in DOM importante: wrap PRIMA di resultsPanel. In modalita'
    // sidebar (CSS grid) l'ordine non conta (le grid-area riposizionano
    // visivamente), ma nel fallback compatto (schermi stretti, flusso
    // normale) si impilano nell'ordine in cui compaiono qui.
    root.appendChild(wrap);
    resultsPanel = getOrCreatePanel(root, 'results-panel');
    interceptResultLinks(resultsPanel);

    // L'unica situazione "vuota" e' la home senza nessun contenuto -
    // dappertutto altrove (altra pagina, o home con gia' uno storico) il
    // prompt sta sempre nella stessa posizione (sidebar sinistra, vedi
    // hero.css .has-history) invece di essere centrato in grande solo la
    // prima volta.
    const isHomePage = window.location.pathname === '/';
    // Contenuti "sotto la ricerca" (homeBelow, es. i colleghi digitali
    // dell'assistente): la home resta quella centrata, con loro sotto la
    // casella; spariscono alla prima richiesta, quando parte la cronologia.
    const belowHero = isHomePage && Array.isArray(initialComponents) && initialComponents.length > 0
        && initialComponents.every((c) => c && c.homeBelow);
    if (belowHero) {
        const homeBelow = el('div', { className: 'home-below' });
        root.appendChild(homeBelow);
        mountComponents(homeBelow, initialComponents);
        const summary = initialComponents.find((c) => c.summary)?.summary;
        const line2 = greeting.querySelector('.hero__greeting-line2');
        if (summary && line2) line2.textContent = summary;
        initialComponents = [];
    }
    const hasInitialContent = Array.isArray(initialComponents) && initialComponents.length > 0;

    if (hasInitialContent) {
        resultsHistory = [
            {
                prompt: null,
                components: initialComponents,
                entities: extractEntities(initialComponents),
                url: window.location.pathname + window.location.search,
            },
        ];
        resultsHistoryIndex = 0;
        resultsHistory[0].id = 0;
        window.history.replaceState({ unoEntry: 0 }, '');
        renderResultsEntry(resultsPanel, resultsHistory[0]);
    }

    if (!isHomePage || hasInitialContent) {
        wrap.classList.add('hero-wrap--top');
        root.classList.add('has-history');
    }

    // Home con cruscotto: la colonna della chat non parte vuota, l'assistente
    // saluta per primo (una frase diversa a ogni apertura).
    if (isHomePage && hasInitialContent) {
        homeGreetingText = homeGreeting();
        renderTranscript(messagesEl);
    }

    // Tasto indietro/avanti del browser: se punta a un url gia' presente
    // nello storico di questa sessione lo rimostriamo dalla cache locale
    // (nessuna richiesta), altrimenti lo richiediamo via AJAX (stesso
    // endpoint della navigazione normale, solo con l'header che fa
    // rispondere JSON invece di una pagina intera) e lo mostriamo senza
    // aggiungerlo allo storico (evita di confondere l'ordine di un
    // tasto indietro con una nuova voce).
    window.addEventListener('popstate', (event) => {
        // Con un pannello aperto, il tasto indietro non deve lasciarlo sopra un'altra pagina.
        closeDrawer();
        const entryId = event.state ? event.state.unoEntry : undefined;
        const byId = entryId === undefined ? -1 : resultsHistory.findIndex((entry) => entry.id === entryId);
        if (byId !== -1) {
            resultsHistoryIndex = byId;
            showEntry(resultsHistory[byId]);
            renderTranscript(messagesEl);
            return;
        }

        const path = window.location.pathname + window.location.search;
        const cachedIndex = resultsHistory.findIndex((entry) => entry.url === path);

        if (cachedIndex !== -1) {
            resultsHistoryIndex = cachedIndex;
            showEntry(resultsHistory[cachedIndex]);
            renderTranscript(messagesEl);
            return;
        }

        fetch(path, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then((res) => res.json())
            .then((data) => {
                renderResultsEntry(resultsPanel, { components: data.components || [], url: path });
            })
            .catch(() => {});
    });
}
