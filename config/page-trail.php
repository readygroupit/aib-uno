<?php

declare(strict_types=1);

/**
 * Il percorso in cima alle pagine ("Home › I tuoi agenti › Clienti da
 * guardare", vedi hero.js): indirizzo => nome e permesso per vederla.
 *
 * La pagina "sopra" e' quella con l'indirizzo piu' lungo che contiene il
 * suo (/clienti/12 sta sotto /clienti); se non e' cosi' si scrive 'parent'.
 * Una pagina nuova con un suo elenco si aggiunge qui.
 */
return [
    '/assistente' => ['label' => 'I tuoi agenti'],
    '/assistente/casi' => ['label' => 'Clienti da guardare'],
    '/assistente/settimana' => ['label' => 'Resoconto della settimana', 'permission' => 'assistant.overview'],
    '/assistente/regole' => ['label' => "Regole dell'assistente", 'permission' => 'assistant.manage'],
    '/assistente/stagioni' => ['label' => 'Periodi forti', 'permission' => 'assistant.manage'],
    '/agenti' => ['label' => 'Agenti', 'permission' => 'agents.view'],
    '/avvisi' => ['label' => 'Avvisi'],
    '/avvisi/preferenze' => ['label' => 'Preferenze'],

    '/oggi' => ['label' => 'La mia giornata', 'permission' => 'planner.view'],
    '/team' => ['label' => 'Il team', 'permission' => 'planner.team'],
    '/orari' => ['label' => 'Orari di lavoro', 'permission' => 'planner.team', 'parent' => '/team'],
    '/ferie' => ['label' => 'Ferie e permessi', 'permission' => 'leaves.view'],
    '/registro' => ['label' => 'Il mio registro', 'permission' => 'worklog.view'],
    '/registro/check-in' => ['label' => 'Cosa ho fatto', 'permission' => 'worklog.view'],
    '/registro/andamento' => ['label' => 'Tempi e andamento', 'permission' => 'worklog.team'],
    '/progetti' => ['label' => 'Progetti', 'permission' => 'users.manage'],
    '/commesse' => ['label' => 'Commesse', 'permission' => 'work_orders.view'],
    '/tipi-commessa' => ['label' => 'Processi di lavoro', 'permission' => 'work_orders.view', 'parent' => '/servizi'],
    '/attivita' => ['label' => "Attivita'", 'permission' => 'tasks.view'],
    '/appuntamenti' => ['label' => 'Calendario', 'permission' => 'appointments.view'],
    '/interventi' => ['label' => 'Interventi', 'permission' => 'interventions.view'],
    '/documenti' => ['label' => 'Documenti', 'permission' => 'documents.view'],

    '/piano-editoriale' => ['label' => 'Piano editoriale', 'permission' => 'editorial.view'],
    '/piano-editoriale/contratti' => ['label' => 'Contratti social', 'permission' => 'editorial.view'],
    '/piano-editoriale/strategie' => ['label' => 'Strategie', 'permission' => 'editorial.view'],
    '/materiali' => ['label' => 'Archivio foto e video', 'permission' => 'media_library.view'],
    '/blog' => ['label' => 'Blog', 'permission' => 'blog.view'],
    '/campagne' => ['label' => 'Campagne', 'permission' => 'campaigns.view'],

    '/clienti' => ['label' => 'Clienti', 'permission' => 'customers.view'],
    '/clienti/temperatura' => ['label' => 'Clienti a rischio', 'permission' => 'client_health.view'],
    '/clienti/costo-lavoro' => ['label' => 'Costo del lavoro', 'permission' => 'reports.view'],
    '/richieste' => ['label' => 'Richieste dei clienti', 'permission' => 'client_requests.view'],
    '/contatti' => ['label' => 'Contatti', 'permission' => 'leads.manage'],
    '/contatti/duplicati' => ['label' => 'Duplicati', 'permission' => 'leads.manage'],
    '/comunicazioni' => ['label' => 'Comunicazioni', 'permission' => 'communications.view'],
    '/pratiche' => ['label' => 'Pratiche', 'permission' => 'cases.view'],
    '/documenti-richiesti' => ['label' => 'Documenti richiesti', 'permission' => 'document_requests.view'],
    '/rimborsi' => ['label' => 'Rimborsi', 'permission' => 'refunds.view'],
    '/modelli-messaggio' => ['label' => 'Modelli di messaggio', 'permission' => 'message_templates.view'],

    '/servizi' => ['label' => 'Servizi', 'permission' => 'services.view'],
    '/servizi-clienti' => ['label' => 'Servizi venduti', 'permission' => 'customer_services.view'],
    '/catalogo' => ['label' => 'Catalogo', 'permission' => 'catalog.view'],
    '/preventivi' => ['label' => 'Preventivi', 'permission' => 'quotes.view'],
    '/scadenzario' => ['label' => 'Scadenzario', 'permission' => 'installments.view'],
    '/fatture' => ['label' => 'Fatture', 'permission' => 'invoices.view'],
    '/fatture/dati-azienda' => ['label' => "Dati dell'azienda", 'permission' => 'invoices.edit'],
    '/spese' => ['label' => 'Spese', 'permission' => 'expenses.view'],
    '/report' => ['label' => 'Report', 'permission' => 'reports.view'],

    '/utenti' => ['label' => 'Utenti', 'permission' => 'users.manage'],
    '/profili' => ['label' => 'Profili e permessi', 'permission' => 'users.manage'],
    '/permessi' => ['label' => 'Permessi', 'permission' => 'users.manage', 'parent' => '/profili'],
    '/profilo' => ['label' => 'Il mio profilo'],
    '/importazione' => ['label' => 'Importa dati', 'permission' => 'users.manage'],
    '/configurazione' => ['label' => 'Configurazione', 'permission' => 'users.manage'],
    '/configurazione/prova' => ['label' => "Modalita' prova", 'permission' => 'users.manage'],
    '/configurazione/social' => ['label' => 'Pagine e profili social', 'permission' => 'users.manage'],
];
