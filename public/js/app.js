// Prima di tutto: la rotella "Sto elaborando" avvolge fetch per tutti i moduli.
import './loader.js';
import { mountPromptShell } from './components/hero.js';
import { openGuide, loadSetupState, setupIsPending } from './onboarding.js';
import './auth.js';
import './components/data-table.js';
import './components/stat-box.js';
import './components/breakdown.js';
import './components/chart.js';
import './components/insight.js';
import './components/panel.js';
import './components/sheet-import.js';
import './components/menu-grid.js';
import './components/form.js';
import './components/dashboard-header.js';
import './components/funnel.js';
import './components/approval-queue.js';
import './components/agent-panel.js';
import './components/profile-header.js';
import './components/permission-summary.js';
import './components/activity-feed.js';
import './components/profile-layout.js';
import './components/claim-table.js';
import './components/customer-list.js';
import './components/customer-profile.js';
import './components/due-board.js';
import './components/service-summary.js';
import './components/notice.js';
import './components/work-order-board.js';
import './components/work-order-summary.js';
import './components/task-board.js';
import './components/task-summary.js';
import './components/type-steps.js';
import './components/page-tabs.js';
import './components/calendar-week.js';
import './components/appointment-summary.js';
import './components/day-plan.js';
import './components/week-plan.js';
import './components/team-plan.js';
import './components/check-in.js';
import './components/worklog-week.js';
import './components/work-insights.js';
import './components/invoice-board.js';
import './components/invoice-summary.js';
import './components/editorial-board.js';
import './components/post-summary.js';
import './components/client-health.js';
import './components/media-library.js';
import './components/media-summary.js';
import './components/request-board.js';
import './components/simple-board.js';
import './components/quote-summary.js';
import './components/notifications.js';
import './components/assistant.js';
import './components/ai-note.js';
import './components/knowledge.js';
import './components/documents.js';
import { checkWorklogNudge } from './worklog-nudge.js';
import './components/setup-checklist.js';
import './components/brand-logos.js';
import './components/social-accounts.js';
import './components/test-mode.js';
import './components/agent-feed.js';
import './components/agent-activity.js';
import './components/agents-board.js';
import './components/projects-board.js';

function boot() {
    const root = document.getElementById('page-root');
    if (!root) {
        // Pagina non autenticata (login, password dimenticata...): il
        // prompt non ha senso li', #page-root non esiste nemmeno.
        return;
    }

    const dataEl = document.getElementById('page-data');
    const payload = dataEl ? JSON.parse(dataEl.textContent) : { components: [] };

    // Il prompt e' sempre presente (vedi mountPromptShell): quello che il
    // server ha renderizzato per questa pagina diventa il suo contenuto
    // iniziale, non viene montato "a parte" come prima - un solo motore
    // di rendering, mai due percorsi diversi per home e resto del sito.
    mountPromptShell(root, payload.components);
}

document.addEventListener('DOMContentLoaded', async () => {
    boot();
    if (!document.getElementById('page-root')) {
        return;
    }

    // Registro attivita': se e' il momento, l'avviso discreto in basso.
    checkWorklogNudge();

    // Su ogni pagina: alimenta il riquadro rosso nella toolbar (hero.js).
    const setup = await loadSetupState();

    // La Guida si apre da sola solo sulla home, finche' l'utente non la
    // spegne con "Non mostrare piu'" (anche se manca ancora qualcosa da
    // configurare: per quello resta il riquadro rosso nella toolbar).
    // window.UNO_SHOW_ONBOARDING e' gia' false da disconnessi o dopo averla
    // spenta. Un progetto puo' non volerla affatto all'avvio ('autoOpen' =>
    // false in config/guide.php, come Uno): allora si apre da sola solo se
    // manca qualcosa di obbligatorio.
    const autoOpen = (window.UNO_GUIDE || {}).autoOpen !== false;
    const pending = setupIsPending(setup);
    if (window.location.pathname === '/' && window.UNO_SHOW_ONBOARDING && (autoOpen || pending)) {
        openGuide({ tab: pending ? 'missing' : null });
    }
});
