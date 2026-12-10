<?php

return [

    'new_ticket' => [
        'heading' => 'Nuevo ticket de soporte',
        'intro' => 'Se ha creado un nuevo ticket de soporte.',
        'reference_label' => 'Referencia',
        'subject_label' => 'Asunto',
        'priority_label' => 'Prioridad',
        'button' => 'Ver ticket',
        'thanks' => 'Gracias',
    ],

    'assigned' => [
        'heading' => 'Ticket asignado a usted',
        'intro' => 'Se le ha asignado un ticket de soporte.',
        'reference_label' => 'Referencia',
        'subject_label' => 'Asunto',
        'priority_label' => 'Prioridad',
        'status_label' => 'Estado',
        'button' => 'Ver ticket',
        'closing' => 'Por favor, revise y responda a la mayor brevedad posible.',
        'thanks' => 'Gracias',
    ],

    'reply' => [
        'heading' => 'Nueva respuesta en :reference',
        'intro' => 'Se ha añadido una nueva respuesta a su ticket de soporte.',
        'subject_label' => 'Asunto',
        'button' => 'Ver ticket',
        'thanks' => 'Gracias',
    ],

    'resolved' => [
        'heading' => 'Ticket resuelto',
        'intro' => 'Su ticket de soporte ha sido resuelto.',
        'reference_label' => 'Referencia',
        'subject_label' => 'Asunto',
        'reopen_note' => 'Si necesita más ayuda, puede reabrir este ticket.',
        'button' => 'Ver ticket',
        'thanks' => 'Gracias',
    ],

    'status_changed' => [
        'heading' => 'Estado del ticket actualizado',
        'intro' => 'El estado de su ticket de soporte ha sido actualizado.',
        'reference_label' => 'Referencia',
        'subject_label' => 'Asunto',
        'previous_status_label' => 'Estado anterior',
        'new_status_label' => 'Nuevo estado',
        'button' => 'Ver ticket',
        'thanks' => 'Gracias',
    ],

    'escalated' => [
        'heading' => 'Ticket escalado',
        'intro' => 'Un ticket de soporte ha sido escalado.',
        'reference_label' => 'Referencia',
        'subject_label' => 'Asunto',
        'priority_label' => 'Prioridad',
        'reason_label' => 'Motivo',
        'attention_note' => 'Se requiere atención inmediata.',
        'button' => 'Ver ticket',
        'thanks' => 'Gracias',
    ],

    'sla_breach' => [
        'heading' => 'Alerta de incumplimiento SLA',
        'intro' => 'Se ha incumplido un SLA en un ticket de soporte.',
        'reference_label' => 'Referencia',
        'subject_label' => 'Asunto',
        'priority_label' => 'Prioridad',
        'breach_type_label' => 'Tipo de incumplimiento',
        'first_response' => 'Primera respuesta',
        'resolution' => 'Resolución',
        'attention_note' => 'Se requiere atención inmediata.',
        'button' => 'Ver ticket',
        'thanks' => 'Gracias',
    ],

    // Agent reply by email. The marker is written as "##- <text> -##";
    // the inbound side cuts any line between "##-" and "-##".
    'reply_marker' => 'Responda por encima de esta línea',
    'agent_reply_hint' => 'Responda a este correo para contestar al cliente, o empiece con #note para una nota interna.',

    'agent_reply_rejected' => [
        'subject' => 'Su respuesta a :reference no se publicó',
        'intro' => 'Su respuesta por correo al ticket :reference no se publicó: :reason',
        'next_step' => 'Abra el ticket para responder allí.',
        'button' => 'Ver ticket',
        'reasons' => [
            'sender_mismatch' => 'se envió desde una dirección que no coincide con su cuenta.',
            'not_authenticated' => 'su servidor de correo no demostró que el mensaje procede de su dominio (DMARC, o SPF y DKIM, no fueron válidos).',
            'authentication_not_configured' => 'la verificación del remitente para respuestas por correo aún no está configurada. Un administrador debe completarla en Ajustes > Respuestas por correo.',
            'domain_not_allowed' => 'no se aceptan respuestas por correo desde su dominio.',
            'no_access' => 'ya no tiene acceso a este ticket.',
            'ticket_not_found' => 'el ticket ya no existe.',
            'empty_body' => 'no se encontró texto nuevo encima del mensaje citado.',
        ],
    ],

];
