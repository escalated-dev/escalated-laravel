<?php

return [

    'new_ticket' => [
        'heading' => 'Nouveau ticket de support',
        'intro' => 'Un nouveau ticket de support a été créé.',
        'reference_label' => 'Référence',
        'subject_label' => 'Objet',
        'priority_label' => 'Priorité',
        'button' => 'Voir le ticket',
        'thanks' => 'Merci',
    ],

    'assigned' => [
        'heading' => 'Ticket qui vous est assigné',
        'intro' => 'Un ticket de support vous a été assigné.',
        'reference_label' => 'Référence',
        'subject_label' => 'Objet',
        'priority_label' => 'Priorité',
        'status_label' => 'Statut',
        'button' => 'Voir le ticket',
        'closing' => 'Veuillez examiner et répondre dans les meilleurs délais.',
        'thanks' => 'Merci',
    ],

    'reply' => [
        'heading' => 'Nouvelle réponse sur :reference',
        'intro' => 'Une nouvelle réponse a été ajoutée à votre ticket de support.',
        'subject_label' => 'Objet',
        'button' => 'Voir le ticket',
        'thanks' => 'Merci',
    ],

    'resolved' => [
        'heading' => 'Ticket résolu',
        'intro' => 'Votre ticket de support a été résolu.',
        'reference_label' => 'Référence',
        'subject_label' => 'Objet',
        'reopen_note' => 'Si vous avez besoin d\'aide supplémentaire, vous pouvez rouvrir ce ticket.',
        'button' => 'Voir le ticket',
        'thanks' => 'Merci',
    ],

    'status_changed' => [
        'heading' => 'Statut du ticket mis à jour',
        'intro' => 'Le statut de votre ticket de support a été mis à jour.',
        'reference_label' => 'Référence',
        'subject_label' => 'Objet',
        'previous_status_label' => 'Statut précédent',
        'new_status_label' => 'Nouveau statut',
        'button' => 'Voir le ticket',
        'thanks' => 'Merci',
    ],

    'escalated' => [
        'heading' => 'Ticket escaladé',
        'intro' => 'Un ticket de support a été escaladé.',
        'reference_label' => 'Référence',
        'subject_label' => 'Objet',
        'priority_label' => 'Priorité',
        'reason_label' => 'Raison',
        'attention_note' => 'Une attention immédiate est requise.',
        'button' => 'Voir le ticket',
        'thanks' => 'Merci',
    ],

    'sla_breach' => [
        'heading' => 'Alerte de violation SLA',
        'intro' => 'Un SLA a été violé sur un ticket de support.',
        'reference_label' => 'Référence',
        'subject_label' => 'Objet',
        'priority_label' => 'Priorité',
        'breach_type_label' => 'Type de violation',
        'first_response' => 'Première réponse',
        'resolution' => 'Résolution',
        'attention_note' => 'Une attention immédiate est requise.',
        'button' => 'Voir le ticket',
        'thanks' => 'Merci',
    ],

    // Agent reply by email. The marker is written as "##- <text> -##";
    // the inbound side cuts any line between "##-" and "-##".
    'reply_marker' => 'Répondez au-dessus de cette ligne',
    'agent_reply_hint' => 'Répondez à cet e-mail pour répondre au client, ou commencez par #note pour une note interne.',

    'agent_reply_rejected' => [
        'subject' => 'Votre réponse à :reference n\'a pas été publiée',
        'intro' => 'Votre réponse par e-mail au ticket :reference n\'a pas été publiée : :reason',
        'next_step' => 'Ouvrez le ticket pour y répondre.',
        'button' => 'Voir le ticket',
        'reasons' => [
            'sender_mismatch' => 'elle a été envoyée depuis une adresse qui ne correspond pas à votre compte.',
            'not_authenticated' => 'votre serveur de messagerie n\'a pas prouvé que le message venait de votre domaine (DMARC, ou SPF et DKIM, ont échoué).',
            'authentication_not_configured' => 'la vérification de l\'expéditeur pour les réponses par e-mail n\'est pas encore configurée. Un administrateur doit la terminer dans Paramètres > Réponses par e-mail.',
            'domain_not_allowed' => 'les réponses par e-mail ne sont pas acceptées depuis votre domaine.',
            'no_access' => 'vous n\'avez plus accès à ce ticket.',
            'ticket_not_found' => 'le ticket n\'existe plus.',
            'empty_body' => 'aucun nouveau texte n\'a été trouvé au-dessus du message cité.',
        ],
    ],

];
