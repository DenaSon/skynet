<?php

use SergiX44\Nutgram\Nutgram;

/** @var Nutgram $bot */
// The original token serves Admin and shared account linking/navigation only.
// Customer commerce belongs to the isolated Sales Bot.
require base_path('app/Interfaces/Telegram/routes/shared.php');
require base_path('app/Interfaces/Telegram/routes/admin.php');
require base_path('app/Interfaces/Telegram/routes/legacy_text.php');
