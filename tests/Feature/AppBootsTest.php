<?php

it('serves the plain home response', function () {
    $this->get('/')->assertOk()->assertSeeText('Chevere Connect');
});

it('answers the framework health check', function () {
    $this->get('/up')->assertOk();
});
