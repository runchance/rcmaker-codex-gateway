<?php

// Only the desktop binary uses these window options. CLI packages ignore them.
return [
    'app' => 'console',
    'title' => 'RCMAKER AI Gateway',
    'width' => 1280,
    'height' => 800,
    'resizable' => true,
    'maximizable' => true,
    'minimizable' => true,
    'tray' => false,
    'close_action' => 'exit',
    'show_on_ready' => true, // Windows: keep the window hidden until the first page finishes loading
    'icon' => null,
];
