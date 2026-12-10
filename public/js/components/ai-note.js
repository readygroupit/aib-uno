import { registerComponent } from './registry.js';
import { el } from '../dom.js';
import { actionsRow } from '../work-ui.js';
import { guideParts } from '../guide.js';
import { aiMark } from '../ai-mark.js';

// Cosa ha capito o preparato l'assistente con l'AI (es. un'email del
// cliente letta e divisa in richieste), con i pulsanti per decidere.
function renderAiNote(data) {
    const guide = guideParts(data.guide, data.title);
    return el('section', { className: 'card ai-note' }, [
        el('div', { className: 'ai-note__head' }, [
            aiMark(),
            el('h2', { className: 'ai-note__title' }, [data.title || "Dall'assistente"]),
            guide.button,
        ]),
        el('p', { className: 'ai-note__text' }, [data.text || '']),
        data.actions && data.actions.length ? actionsRow(data.actions) : null,
    ]);
}

registerComponent('ai-note', renderAiNote);
