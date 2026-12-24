<?php

it('serves the existing homepage', function () {
    $this->get('/')->assertOk()->assertViewIs('welcome');
});
