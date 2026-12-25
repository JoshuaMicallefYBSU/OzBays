<?php

// Which airports staff can work on. A person's divisions come from their roles in OzSystems (config/ozsystems.php there
// has the same two lists, which have to match these).
return [
    // An airport's division is one of these keys: "division" in its file
    'names' => [
        'PAC' => 'Pacific (VATPAC)',
        'USA' => 'United States (VATUSA)',
    ],

    // Attributes that only count in the divisions OzSystems says they do. Anything else counts everywhere.
    'attributes' => [
        'approve changes', 'update status', 'view data', 'import airports', 'delete airports',
        'review applications', 'view assignment logs',
    ],
];
