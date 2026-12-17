<?php

declare(strict_types=1);

use TaxID\Etims\Decimal;
use TaxID\Etims\Tests\Assert;

return [
    'normalises like Python str(Decimal)' => function (): void {
        Assert::same('1.50', Decimal::normalize('001.50'));
        Assert::same('0.5', Decimal::normalize('.5'));
        Assert::same('-3', Decimal::normalize(' -3 '));
        Assert::same('250', Decimal::normalize(250));
        Assert::same('5.', Decimal::of('5.')->toString() . '.', 'a trailing dot has no fraction');
    },
    'rejects floats and scientific notation' => function (): void {
        Assert::throws(InvalidArgumentException::class, fn () => Decimal::normalize('1e5'), '/not a plain decimal/');
        Assert::throws(InvalidArgumentException::class, fn () => Decimal::normalize('abc'));
        Assert::throws(TypeError::class, fn () => Decimal::normalize(0.1));
    },
    'rounds half up, away from zero' => function (): void {
        foreach (['0.005' => '0.01', '0.015' => '0.02', '-0.005' => '-0.01', '2.675' => '2.68', '-2.675' => '-2.68',
                  '1.0049999' => '1.00', '999.995' => '1000.00', '0.004' => '0.00', '-0.004' => '0.00'] as $in => $out) {
            Assert::same($out, Decimal::of($in)->toFixed(2), $in);
        }
    },
    'divides to 40 places like big.js DP=40 RM=1' => function (): void {
        Assert::same('5000.0000000000000000000000000000000000000000', Decimal::of('5800')->div('1.16')->toString());
        Assert::same('0.3333333333333333333333333333333333333333', Decimal::of('1')->div('3')->toString());
        Assert::same('-0.6666666666666666666666666666666666666667', Decimal::of('-2')->div('3')->toString());
        Assert::same('8620689.6465517241379310344827586206896551724138', Decimal::of('9999999.99')->div('1.16')->toString());
        Assert::throws(InvalidArgumentException::class, fn () => Decimal::of('1')->div('0'), '/zero/');
    },
    'adds, subtracts, multiplies exactly' => function (): void {
        Assert::same('0.3', Decimal::of('0.1')->plus('0.2')->toString());
        Assert::same('-0.05', Decimal::of('1.95')->minus('2')->toString());
        Assert::same('33332999.966667', Decimal::of('9999999.99')->times('3.3333')->toString());
        Assert::same('0.00', Decimal::of('-0.00')->toString(), 'zero keeps its scale and drops the sign');
        Assert::same(-1, Decimal::of('-1')->compare('0.5'));
        Assert::true(Decimal::of('2.50')->equals('2.5'));
    },
    'handles numbers past 64-bit integers' => function (): void {
        $big = Decimal::of('92233720368547758070.01');
        Assert::same('184467440737095516140.02', $big->plus($big)->toString());
        Assert::same('8507059173023461584741535452830621080061.4001000', $big->times($big)->toFixed(7));
    },
];
