<?php
/**
 * NomiraX for WiseCP: the public route NomiraX posts replies to
 * (POST {wisecp}/api/v1/nomirax/webhook, authenticated by the HMAC signature, not by a WiseCP key).
 * The WiseCP docs say routes needed before hooks load belong here; hooks.php registers it too.
 */

if (!defined('NOMIRAX_ROUTE_REGISTERED')) {
    define('NOMIRAX_ROUTE_REGISTERED', true);
    Hook::add('filter:api.routes', 20, function (array &$routes, &$audience) {
        if ($audience !== 'module') {
            return;
        }
        foreach ($routes as $r) {
            if (($r[1] ?? '') === 'nomirax/webhook') {
                return;
            }
        }
        $routes[] = ['POST', 'nomirax/webhook', 'Module:Addons/NomiraX', 'webhook', true];
    });
}
