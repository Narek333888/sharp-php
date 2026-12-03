<?php

// The shop (PHP): plain PHP code calling the C# library in ../Pricing, which SharpPHP compiles (when it changes).

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use SharpPhp\Project;
use SharpPhp\Runtime\System\ArgumentException;
use SharpPhp\Runtime\System\ArgumentOutOfRangeException;
use Shop\Pricing\CustomerTier;
use Shop\Pricing\LineItem;
use Shop\Pricing\PriceCalculator;

Project::fromDirectory(__DIR__)->autoload();

$calculator = new PriceCalculator();
$cart = [new LineItem('BOOK-1', '12.50', 2), new LineItem('PEN-7', '1.15', 3), new LineItem('BAG-2', '0.1', 3)];

echo $calculator->quoteFor($cart, CustomerTier::Regular), PHP_EOL;
echo $calculator->quoteFor($cart, CustomerTier::Silver), PHP_EOL;
echo $calculator->quoteFor($cart, CustomerTier::Gold, 'save10'), PHP_EOL;
echo (new PriceCalculator('0.07'))->quoteFor([new LineItem('CHAIR', '49.995', 1)], CustomerTier::Gold), PHP_EOL;

try {
    $calculator->quoteFor([], CustomerTier::Gold);
} catch (ArgumentException $e) {
    echo $e->getMessage(), PHP_EOL;
}

try {
    new PriceCalculator('1.5');
} catch (ArgumentOutOfRangeException $e) {
    echo $e->getMessage(), PHP_EOL;
}
