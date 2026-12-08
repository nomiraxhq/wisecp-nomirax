<?php
// WiseCP does not autoload a module's src/ (dev.wisecp.com/en/module-anatomy): load it here.
foreach (['Store', 'Http', 'Settings', 'WiseApi', 'NxClient', 'Events', 'Outbox', 'Inbound', 'Sync'] as $nomiraxClass) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . $nomiraxClass . '.php';
}
unset($nomiraxClass);
