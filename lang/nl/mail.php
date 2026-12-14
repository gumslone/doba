<?php

declare(strict_types=1);

return [
    'booking_subject' => 'Uw boeking :reference is bevestigd',
    'booking_intro' => 'Dank u, :name — we verheugen ons op uw komst.',

    'pre_arrival_subject' => 'Uw verblijf bij :hotel komt eraan',
    'pre_arrival_heading' => 'Tot snel, :name',
    'pre_arrival_intro' => 'We verheugen ons erop u op :date bij :hotel te verwelkomen.',
    'check_in_from' => 'Inchecken vanaf',
    'address' => 'Adres',
    'phone' => 'Telefoon',
    'pre_arrival_balance' => 'Er staat nog :amount open voor uw verblijf. U kunt dit nu online voldoen — dan begint uw aankomst met een sleutel in plaats van een pinautomaat.',
    'pre_arrival_time_ask' => 'Weet u al hoe laat u aankomt? Laat het ons weten op uw boekingspagina — dan staat uw kamer klaar.',
    'pre_arrival_outro' => 'Goede reis — tot snel.',

    'post_stay_subject' => 'Bedankt voor uw verblijf bij :hotel',
    'post_stay_heading' => 'Bedankt, :name',
    'post_stay_intro' => 'We hopen dat u een fijn verblijf had bij :hotel. Het was ons een genoegen.',
    'post_stay_invoice' => 'Uw factuur staat op uw boekingspagina — handig voor de declaratie.',
    'post_stay_outro' => 'We verwelkomen u graag opnieuw.',

    'post_stay_review_ask' => 'Heeft u een minuutje? Een korte beoordeling op uw boekingspagina helpt andere reizigers — en ons — meer dan u denkt. Alleen echte gasten kunnen er een schrijven.',

    // Unfinished-booking reminder (§13)
    'recovery_subject' => 'Uw kamer bij :hotel is nog vrij',
    'recovery_heading' => 'Twijfelt u nog, :name?',
    'recovery_intro' => 'U bent een boeking bij :hotel voor :date begonnen en heeft die niet afgerond. De kamer is nog beschikbaar; verdergaan waar u was gebleven kost een minuut.',
    'recovery_button' => 'Boeking afronden',
    'recovery_outro' => 'Bent u van gedachten veranderd, dan hoeft u niets te doen: er is niets afgeschreven en er wordt niets vastgehouden. Wij schrijven u hier niet nog eens over.',

    // Online check-in (§12)
    'pre_arrival_checkin' => 'Bespaar tijd aan de balie: check online in via uw boekingspagina, dan hoeft u bij aankomst alleen nog te tekenen.',
    'post_stay_book_again' => 'Boek de volgende keer rechtstreeks bij ons via :url — als terugkerende gast krijgt u :percent% korting.',

    // Cancellation, to the guest; and the hotel's own copy of the news.
    'cancelled_subject' => 'Uw boeking :reference bij :hotel is geannuleerd',
    'cancelled_heading' => 'Uw boeking is geannuleerd',
    'cancelled_intro' => 'Hierbij bevestigen wij dat uw verblijf bij :hotel is geannuleerd. U hoeft verder niets te doen.',
    'cancelled_voucher' => ':amount is teruggezet op uw cadeaubon en kan opnieuw worden gebruikt.',
    'cancelled_refund' => 'Volgens de voorwaarden van uw tarief krijgt u :amount terug. Wij betalen terug op de manier waarop u heeft betaald; bij kaartbetalingen duurt het meestal enkele werkdagen voordat het zichtbaar is.',
    'cancelled_no_refund' => 'Volgens de voorwaarden van uw tarief wordt de reeds betaalde :amount niet terugbetaald.',
    'cancelled_nothing_paid' => 'Er was nog niets betaald, dus er valt niets terug te betalen.',
    'cancelled_outro' => 'Jammer dat het deze keer niet doorgaat; wij hopen u een andere keer bij :hotel te mogen verwelkomen.',
    'notice_booked_subject' => 'Nieuwe boeking :reference — :name, aankomst :date',
    'notice_cancelled_subject' => 'Geannuleerd: :reference — :name, :date',
    'notice_booked_heading' => 'Een nieuwe boeking',
    'notice_cancelled_heading' => 'Een boeking is geannuleerd',
    'notice_nights' => '{1} :count nacht|[2,*] :count nachten',
    'notice_guests' => '{1} :count gast|[2,*] :count gasten',
    'notice_paid' => 'tot nu toe betaald: :amount',
    'notice_requests' => 'De gast schreef:',
    'notice_voucher_restored' => ':amount is automatisch teruggezet op de cadeaubon.',
    'notice_refund_owed' => 'Er moet :amount worden terugbetaald. Open de boeking om dat te doen.',
    'notice_no_refund' => 'Er hoeft niets terugbetaald te worden: de betaalde :amount is volgens het geboekte tarief niet restitueerbaar.',
    'notice_open' => 'Boeking openen',

    // Staff: a forgotten password, and an invitation.
    'staff_reset_subject' => 'Nieuw wachtwoord kiezen',
    'staff_reset_heading' => 'Een nieuw wachtwoord',
    'staff_reset_body' => 'Er is een nieuw wachtwoord aangevraagd voor uw account bij :hotel. Als u dat was, kies het dan met de knop hieronder.',
    'staff_reset_button' => 'Nieuw wachtwoord kiezen',
    'staff_reset_expiry' => 'De link is :minutes minuten geldig en werkt één keer. Hebt u er niet om gevraagd, negeer dit bericht dan: uw wachtwoord blijft zoals het is.',
    'staff_invite_subject' => 'Uw account',
    'staff_invite_heading' => 'Welkom bij het team',
    'staff_invite_body' => 'Er is een account voor u aangemaakt in het boekingssysteem van :hotel, met de rol :role.',
    'staff_invite_login' => 'U logt in met dit adres: :email',
    'staff_invite_button' => 'Wachtwoord kiezen',
    'staff_invite_expiry' => 'De link is :hours uur geldig. Vraag daarna een nieuwe uitnodiging aan.',
];
