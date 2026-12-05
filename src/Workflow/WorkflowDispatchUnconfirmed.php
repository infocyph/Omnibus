<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Workflow;

/** A known workflow delivery arrived before its publication was reconciled. */
final class WorkflowDispatchUnconfirmed extends \RuntimeException {}
