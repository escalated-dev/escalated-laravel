<?php

return [

    'new_ticket' => [
        'heading' => 'Neues Support-Ticket',
        'intro' => 'Ein neues Support-Ticket wurde erstellt.',
        'reference_label' => 'Referenz',
        'subject_label' => 'Betreff',
        'priority_label' => 'Priorität',
        'button' => 'Ticket ansehen',
        'thanks' => 'Vielen Dank',
    ],

    'assigned' => [
        'heading' => 'Ticket Ihnen zugewiesen',
        'intro' => 'Ihnen wurde ein Support-Ticket zugewiesen.',
        'reference_label' => 'Referenz',
        'subject_label' => 'Betreff',
        'priority_label' => 'Priorität',
        'status_label' => 'Status',
        'button' => 'Ticket ansehen',
        'closing' => 'Bitte überprüfen und antworten Sie so bald wie möglich.',
        'thanks' => 'Vielen Dank',
    ],

    'reply' => [
        'heading' => 'Neue Antwort zu :reference',
        'intro' => 'Eine neue Antwort wurde zu Ihrem Support-Ticket hinzugefügt.',
        'subject_label' => 'Betreff',
        'button' => 'Ticket ansehen',
        'thanks' => 'Vielen Dank',
    ],

    'resolved' => [
        'heading' => 'Ticket gelöst',
        'intro' => 'Ihr Support-Ticket wurde gelöst.',
        'reference_label' => 'Referenz',
        'subject_label' => 'Betreff',
        'reopen_note' => 'Wenn Sie weitere Hilfe benötigen, können Sie dieses Ticket erneut öffnen.',
        'button' => 'Ticket ansehen',
        'thanks' => 'Vielen Dank',
    ],

    'status_changed' => [
        'heading' => 'Ticket-Status aktualisiert',
        'intro' => 'Der Status Ihres Support-Tickets wurde aktualisiert.',
        'reference_label' => 'Referenz',
        'subject_label' => 'Betreff',
        'previous_status_label' => 'Vorheriger Status',
        'new_status_label' => 'Neuer Status',
        'button' => 'Ticket ansehen',
        'thanks' => 'Vielen Dank',
    ],

    'escalated' => [
        'heading' => 'Ticket eskaliert',
        'intro' => 'Ein Support-Ticket wurde eskaliert.',
        'reference_label' => 'Referenz',
        'subject_label' => 'Betreff',
        'priority_label' => 'Priorität',
        'reason_label' => 'Grund',
        'attention_note' => 'Sofortige Aufmerksamkeit ist erforderlich.',
        'button' => 'Ticket ansehen',
        'thanks' => 'Vielen Dank',
    ],

    'sla_breach' => [
        'heading' => 'SLA-Verletzungswarnung',
        'intro' => 'Ein SLA wurde bei einem Support-Ticket verletzt.',
        'reference_label' => 'Referenz',
        'subject_label' => 'Betreff',
        'priority_label' => 'Priorität',
        'breach_type_label' => 'Verletzungstyp',
        'first_response' => 'Erste Antwort',
        'resolution' => 'Lösung',
        'attention_note' => 'Sofortige Aufmerksamkeit ist erforderlich.',
        'button' => 'Ticket ansehen',
        'thanks' => 'Vielen Dank',
    ],

    // Agent reply by email. The marker is written as "##- <text> -##";
    // the inbound side cuts any line between "##-" and "-##".
    'reply_marker' => 'Oberhalb dieser Zeile antworten',
    'agent_reply_hint' => 'Antworten Sie auf diese E-Mail, um dem Kunden zu antworten, oder beginnen Sie mit #note für eine interne Notiz.',

    'agent_reply_rejected' => [
        'subject' => 'Ihre Antwort auf :reference wurde nicht veröffentlicht',
        'intro' => 'Ihre E-Mail-Antwort auf Ticket :reference wurde nicht veröffentlicht: :reason',
        'next_step' => 'Öffnen Sie das Ticket, um dort zu antworten.',
        'button' => 'Ticket ansehen',
        'reasons' => [
            'sender_mismatch' => 'sie wurde von einer Adresse gesendet, die nicht zu Ihrem Konto passt.',
            'not_authenticated' => 'Ihr Mailserver hat nicht nachgewiesen, dass die Nachricht von Ihrer Domain stammt (DMARC bzw. SPF und DKIM nicht bestanden).',
            'authentication_not_configured' => 'die Absenderprüfung für Antworten per E-Mail ist noch nicht eingerichtet. Ein Administrator muss sie unter Einstellungen > Antworten per E-Mail abschließen.',
            'domain_not_allowed' => 'Antworten per E-Mail werden von Ihrer Domain nicht angenommen.',
            'no_access' => 'Sie haben keinen Zugriff mehr auf dieses Ticket.',
            'ticket_not_found' => 'das Ticket existiert nicht mehr.',
            'empty_body' => 'über der zitierten Nachricht wurde kein neuer Text gefunden.',
        ],
    ],

];
