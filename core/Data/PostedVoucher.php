<?php

namespace OpenHisab\Data;

final class PostedVoucher
{
    public function __construct(
        public int $id,
        public string $number,
        public string $hash,
    ) {}
}
