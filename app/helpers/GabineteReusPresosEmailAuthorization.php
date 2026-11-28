<?php
declare(strict_types=1);

/** Política específica para disponibilizar o resumo de réus presos por e-mail. */
final class GabineteReusPresosEmailAuthorization
{
    /** @param list<string> $profiles */
    public static function canSendSummary(array $profiles): bool
    {
        return count(array_intersect($profiles, ['ADMIN', 'CHEFIA', 'MAGISTRADA'])) > 0;
    }
}
