<?php

return [
    'socket' => env('GAME_ENGINE_SOCKET', ''),
    // A native UCI binary can be used on servers that deploy without Node.
    'engine_binary' => env('CHESS_ENGINE_BINARY', ''),
    'node_binary' => env('CHESS_NODE_BINARY', 'node'),
];
