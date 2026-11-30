<?php

namespace Engine\Database\PostgreSQL;

class SqlExpression
{
    public function __construct(
        readonly public string $expression,
    ) {}
}
