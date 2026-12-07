<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Alerte des courses non terminées : mode test
    |--------------------------------------------------------------------------
    |
    | Normalement, l'administration est alertée quand une course n'est pas
    | terminée 30 minutes après sa durée estimée. Pour vérifier que l'alerte
    | arrive vraiment, mettez COURSES_ALERTE_TEST_MINUTES=5 sur Render :
    | l'alerte part alors 5 minutes après l'acceptation, quelle que soit la
    | durée du trajet. Supprimez la variable pour revenir à la règle normale.
    |
    */
    'alerte_test_minutes' => (int) env('COURSES_ALERTE_TEST_MINUTES', 0),
];
