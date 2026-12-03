<?php

namespace App\Services;

use RuntimeException;

/**
 * Бітрікс24 свідомо відмовив у токені (відкликаний доступ, згорілий
 * refresh-токен, перевстановлений застосунок). На відміну від збою мережі чи
 * 5xx, повтор тут нічого не дасть — потрібна нова авторизація.
 */
class BitrixTokenRejected extends RuntimeException {}
