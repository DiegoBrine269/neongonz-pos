<?php

use App\Models\OrderItem;
use Brick\Math\BigDecimal;

describe('OrderItem::roundUpToStep', function () {
    it('redondea hacia arriba al múltiplo de $5', function (string $amount, string $expected) {
        expect((string) OrderItem::roundUpToStep(BigDecimal::of($amount)))->toBe($expected);
    })->with([
        '0 se queda en 0' => ['0', '0.00'],
        'un centavo' => ['0.01', '5.00'],
        'múltiplo exacto' => ['10.00', '10.00'],
        'un centavo arriba de un múltiplo' => ['10.01', '15.00'],
        'casi el siguiente' => ['14.99', '15.00'],
        'arriba de la mitad' => ['153', '155.00'],
        'abajo de la mitad (no redondea hacia abajo)' => ['151', '155.00'],
        'monto grande' => ['11111.04', '11115.00'],
    ]);
});

describe('OrderItem::calculateSubtotal', function () {
    it('redondea a centavos y luego al múltiplo de $5', function (array $item, bool $byArea, string $expected) {
        expect((string) OrderItem::calculateSubtotal($item, $byArea))->toBe($expected);
    })->with([
        'por pieza exacto' => [['quantity' => 3, 'unit_price' => 100], false, '300.00'],
        'por pieza, 1.5 × 99.99 = 149.99' => [['quantity' => 1.5, 'unit_price' => 99.99], false, '150.00'],
        'por pieza, 2 × 76 = 152' => [['quantity' => 2, 'unit_price' => 76], false, '155.00'],
        'por m², 1.2 × 0.8 × 2 × 100 = 192' => [['quantity' => 2, 'unit_price' => 100, 'width' => 120, 'height' => 80], true, '195.00'],
        'por m², 0.5 × 0.5 × 1 × 100 = 25' => [['quantity' => 1, 'unit_price' => 100, 'width' => 50, 'height' => 50], true, '25.00'],
        'sin medidas ignora ancho y alto' => [['quantity' => 1, 'unit_price' => 101, 'width' => 50, 'height' => 50], false, '105.00'],
        'precio 0' => [['quantity' => 2, 'unit_price' => 0], false, '0.00'],
    ]);
});
