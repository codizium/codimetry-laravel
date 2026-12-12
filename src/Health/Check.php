<?php

namespace Codizium\Codimetry\Health;

interface Check
{
    /** Return null to leave the component out of this report (for example, nothing to check). */
    public function run(): ?Result;
}
