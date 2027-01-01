# Employee bank accounts

An employee's payout account is saved from the employee form, the employee profile, **My profile**, or the employee import.

## Saving

- Account number is what an account needs (`ifsc` is optional across all banks via `App\Support\BankName::ifscOptional()`). An active account with an account number counts as payable; Kotak accounts (by `KKBK*` IFSC or Kotak bank name) route into Kotak to Kotak and all others go to Kotak to Other.
- When an import leaves IFSC blank for the same account number, any previously saved IFSC on that account is kept.
- A blank bank name is filled from the IFSC (`App\Support\BankName::toStore()`). An IFSC from a bank that list does not know is saved as its four-letter code followed by `Bank`, so the account is kept.
- A blank beneficiary uses the employee's name.
- On the employee form, filling only the account number saves cleanly without requiring IFSC; filling only the IFSC asks for the missing account number.
- Saving a change keeps the old account as history. One account is active.

## Where it shows

Employee profile, **My profile**, the salary sheet Excel and PDF, **Payout Excel**, bank files, and salary slips.
