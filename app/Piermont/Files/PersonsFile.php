<?php

namespace App\Piermont\Files;

use App\Piermont\Customers;
use Illuminate\Support\Carbon;

/**
 * Cardholders. Names, date of birth, gender, status and street address come
 * from Ericsson; state, postal code, email and phone come from the lottery
 * database because Ericsson's export does not carry them. SSNs and ID
 * document numbers are not sent.
 */
class PersonsFile extends EventFile
{
    public function __construct(private Customers $customers) {}

    public function type(): string
    {
        return 'persons';
    }

    public function eventTypes(): array
    {
        return ['person_created', 'person_updated'];
    }

    public function columns(): array
    {
        return [
            'event_type', 'event_status', 'event_lifecycle_id', 'external_event_id', 'timestamp',
            'external_entity_id', 'status', 'status_detail', 'status_fraud', 'gender', 'birth_date',
            'document_ssn', 'name_first', 'name_last', 'document_id_card', 'document_license',
            'document_passport', 'addresses.0.type', 'addresses.0.line_1', 'addresses.0.line_2',
            'addresses.0.city', 'addresses.0.state', 'addresses.0.postal_code', 'addresses.0.country_code',
            'emails.0.email_address', 'phones.0.phone_number', 'phones.0.type', 'entity_token',
            'external_entity_ids.0.external_entity_id', 'external_entity_ids.0.designation',
            'device.external_device_id', 'device.ip_address_v4', 'device.ip_address_v6', 'NAICS Code',
        ];
    }

    public function records(): array
    {
        $records = [];

        foreach ($this->customers->holders() as $id => $holder) {
            $user = $this->customers->lotteryUser($id);
            $phone = preg_replace('/\D/', '', (string) $user?->phone);

            if (! $user) {
                $this->warn('Persons with no matching lottery user (no state, postal code, email or phone)');
            } elseif (! $user->state || ! $user->zip) {
                $this->warn('Persons whose lottery user has no state or postal code');
            }

            $records[$id] = [
                // source_as_of is already UTC: the snapshot this state was read from.
                'timestamp' => $this->iso(Carbon::parse($holder->source_as_of, 'UTC')),
                'external_entity_id' => $id,
                'status' => $holder->status === 'ACTIVE' ? 'active' : 'inactive',
                'status_detail' => $holder->status,
                'gender' => in_array($gender = strtolower((string) $holder->gender), ['male', 'female'], true) ? $gender : null,
                'birth_date' => $holder->date_of_birth,
                'name_first' => $holder->first_name,
                'name_last' => $holder->last_name,
                'addresses.0.type' => 'primary',
                'addresses.0.line_1' => $holder->address_line1 ?? $user?->address1,
                'addresses.0.line_2' => $holder->address_line1 ? $holder->address_line2 : $user?->address2,
                'addresses.0.city' => $holder->city ?? $user?->city,
                'addresses.0.state' => $user?->state,
                'addresses.0.postal_code' => $user?->zip,
                'addresses.0.country_code' => strlen((string) $holder->country_of_residence) === 2 ? $holder->country_of_residence : 'US',
                'emails.0.email_address' => $user?->email,
                // The lottery app stores US numbers as ten digits.
                'phones.0.phone_number' => strlen($phone) === 10 ? '+1'.$phone : null,
                'phones.0.type' => strlen($phone) === 10 ? 'cell' : null,
                'NAICS Code' => config('piermont.naics_code'),
            ];
        }

        return $records;
    }
}
