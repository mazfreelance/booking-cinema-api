<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case DebitCard = 'debit_card';
    case BankTransfer = 'bank_transfer';
    case CryptoWallet = 'crypto_wallet';
}
