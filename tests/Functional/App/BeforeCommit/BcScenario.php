<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit;

/**
 * What the before-commit suite's hooks do, and the parents they checked.
 */
final class BcScenario
{
    /**
     * Whether an entry names its parent through parentsToValidate().
     */
    public static bool $nameParents = true;

    /**
     * Whether an entry's beforeSave() hook queues its parent instead.
     */
    public static bool $queueFromHook = false;

    /**
     * The name of each parent checked, in order.
     *
     * @var list<string>
     */
    public static array $checked = [];

    /**
     * The path of the request each check's context carried, in order.
     *
     * @var list<string>
     */
    public static array $checkedPaths = [];

    /**
     * What the kernel logged.
     *
     * @var list<string>
     */
    public static array $logged = [];

    public static function reset(): void
    {
        self::$logged = [];
        self::$nameParents = true;
        self::$queueFromHook = false;
        self::$checked = [];
        self::$checkedPaths = [];
    }
}
