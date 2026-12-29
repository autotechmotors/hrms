# Employee bank accounts

An employee's payout account is saved from the employee form, the employee profile, **My profile**, or the employee import.

## Saving

- Account number and IFSC are what an account needs. A Kotak account (`Kotak`, `Kotak Bank`, `Kotak Mahindra Bank`) needs only the bank name and account number. Its IFSC may stay blank (`App\Support\BankName::ifscOptional()`), and the account still counts as payable and goes into Kotak to Kotak. A filled IFSC is always checked and decides the bank.
- When an import leaves IFSC blank for the same Kotak account number, the KKBK IFSC already saved is kept.
- A blank bank name is filled from the IFSC (`App\Support\BankName::toStore()`). An IFSC from a bank that list does not know is saved as its four-letter code followed by `Bank`, so the account is kept.
- A blank beneficiary uses the employee's name.
- On the employee form, filling only the account number or only the IFSC asks for the missing one, except a Kotak account without an IFSC.
- Saving a change keeps the old account as history. One account is active.

## Where it shows

Employee profile, **My profile**, the salary sheet Excel and PDF, **Payout Excel**, bank files, and salary slips.
