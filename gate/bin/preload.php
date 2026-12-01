<?php

// Loads the gate's own classes from this checkout before any autoloader runs,
// so a checkout under test that ships its own copy of gate/src is never used
// to judge itself.
foreach (glob(dirname(__DIR__).'/src/*.php') ?: [] as $file) {
    require_once $file;
}
