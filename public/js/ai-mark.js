import { el } from './dom.js';
import { icon } from './icons.js';

/**
 * La stellina dell'AI: su tutto quello che ha scritto, letto o preparato
 * l'assistente con l'AI (un sollecito scritto sul cliente, un'email letta,
 * il commento del resoconto). Quello che viene da una regola (una scadenza
 * passata, un pagamento in ritardo) non ce l'ha: cosi' si vede la differenza.
 */
export function aiMark(title = "Scritto dall'assistente con l'AI") {
    return el('span', { className: 'ai-mark', title, 'aria-label': title }, [icon('sparkle'), 'AI']);
}
