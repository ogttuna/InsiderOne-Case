<?php

namespace App\Enums;

/**
 * Who wrote a revision's texts: the model (the generated draft) or the marketer (an edit).
 */
enum RevisionSource: string
{
    case Generated = 'generated';
    case Edited = 'edited';
}
