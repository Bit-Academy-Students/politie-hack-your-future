<?php

declare(strict_types=1);

function isSocialApp(array $app): bool
{
    // Apple plaatst sommige sociale apps onder nieuws, video of andere categorieën.
    return (int) $app['category_id'] === 6005 || in_array((string) $app['app_id'], [
        '389801252',  // Instagram
        '835599320',  // TikTok
        '447188370',  // Snapchat
        '333903271',  // Twitter/X
        '544007664',  // YouTube
        '288429040',  // LinkedIn
        '429047995',  // Pinterest
        '460177396',  // Twitch
        '1386412985', // WhatsApp Business
        '1064216828', // Reddit
    ], true);
}
