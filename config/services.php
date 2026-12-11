<?php

return [

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    // PDFBox runs as one java process per PDF (App\Service\PDFBoxService).
    'pdfbox' => [
        'java' => env('PDFBOX_JAVA', '/usr/bin/java'),
        // Without a cap, each JVM may take a quarter of the container's memory.
        'max_heap' => env('PDFBOX_MAX_HEAP', '1g'),
        // Seconds per process. A scan can run three (PDFBox, pdftk, PDFBox again), and all of
        // them must finish inside Horizon's 1800s job timeout, or the worker is killed and the
        // process is left running.
        'timeout' => (int) env('PDFBOX_TIMEOUT', 500),
    ],

];
