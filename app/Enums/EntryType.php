<?php

namespace App\Enums;

enum EntryType: string
{
    case Schedule = 'schedule';
    case Expense = 'expense';
    case Message = 'message';
    case Document = 'document';
    case Client = 'client';
    case Payment = 'payment';
    case Unit = 'unit';
}
