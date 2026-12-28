<?php

/**
 * Validates the slot a booking_slot form field was submitted with.
 *
 * @package    ArtisanPack_UI
 * @subpackage Bookings
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.2.3
 */

declare( strict_types=1 );

namespace ArtisanPackUI\Bookings\Rules;

use ArtisanPackUI\Bookings\Integrations\Forms\BookingSlotField;
use ArtisanPackUI\Bookings\Integrations\Forms\FormBookingListener;
use ArtisanPackUI\Bookings\Services\BookingService;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses a slot the form cannot book, before the submission is stored.
 *
 * A picked slot names its own service, so the rule checks that the field offers
 * that service and that the time is still free.
 *
 * A bare instant, the no-JavaScript fallback, leaves the service to the form's
 * `_booking_service_slug` field. The rule reads that answer from beside the
 * field and refuses a service the field does not offer. Its availability is left
 * to {@see FormBookingListener}, as is a fallback that names no service: on a
 * multi-step form, that answer may still be on a later step.
 *
 * An empty value is left to the field's own `required`/`nullable` rule.
 *
 * @package    ArtisanPack_UI
 * @subpackage Bookings
 *
 * @since      1.2.3
 */
final class BookableSlot implements DataAwareRule, ValidationRule
{
    /**
     * The data being validated.
     *
     * @since 1.2.3
     *
     * @var array<string, mixed>
     */
    private array $data = [];

    /**
     * Constructs the rule.
     *
     * @since 1.2.3
     *
     * @param  array<string, mixed>  $config  The booking_slot field's `field_config`.
     */
    public function __construct(
        private readonly array $config,
    ) {
    }

    /**
     * Receives the data being validated.
     *
     * @since 1.2.3
     *
     * @param  array<string, mixed>  $data  The data.
     *
     * @return static The rule.
     */
    public function setData( array $data ): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * Fails a slot this form cannot book.
     *
     * @since 1.2.3
     *
     * @param  string  $attribute  The attribute being validated.
     * @param  mixed  $value  The submitted value.
     * @param  Closure  $fail  Reports a failure.
     *
     * @return void
     */
    public function validate( string $attribute, mixed $value, Closure $fail ): void
    {
        [ $status, $slot ] = self::readSlot( $value );

        if ( 'empty' === $status ) {
            return;
        }

        if ( 'malformed' === $status ) {
            $fail( __( 'The chosen time could not be read. Please choose another slot.' ) );

            return;
        }

        $isBookable = 'bare' === $status
            ? $this->allowsFallbackService( $attribute )
            : BookingSlotField::offersService( $this->config, $slot['service_slug'] )
                && app( BookingService::class )->formSubmissionIsBookable( $slot );

        if ( ! $isBookable ) {
            $fail( __( 'That time is no longer available. Please choose another slot.' ) );
        }
    }

    /**
     * Checks the service named beside a bare instant.
     *
     * A field with no services offered no time to choose in the first place, so
     * it refuses every instant, whether or not a service was named.
     *
     * @since 1.2.3
     *
     * @param  string  $attribute  The booking_slot attribute, such as `formData.appointment`.
     *
     * @return bool False when the field cannot book the instant.
     */
    private function allowsFallbackService( string $attribute ): bool
    {
        if ( [] === BookingSlotField::serviceSlugs( $this->config ) ) {
            return false;
        }

        $position = strrpos( $attribute, '.' );
        $prefix   = false === $position ? '' : substr( $attribute, 0, $position + 1 );
        $slug     = data_get( $this->data, $prefix . FormBookingListener::SERVICE_SLUG_FIELD );

        if ( null === $slug || ( is_string( $slug ) && '' === trim( $slug ) ) ) {
            return true;
        }

        return is_scalar( $slug ) && BookingSlotField::offersService( $this->config, (string) $slug );
    }

    /**
     * Classifies a submitted slot value for the availability rule.
     *
     * The JavaScript picker writes its choice as the same small JSON object
     * {@see FormBookingListener} reads — a string service and instant and a
     * scalar (or null) provider — and only that shape can be re-checked here.
     * The value is sorted into four outcomes:
     *
     * - `empty`: nothing was chosen.
     * - `bare`: a non-JSON instant that names no service of its own.
     * - `malformed`: a JSON object the picker could not have written — a missing
     *   or non-string service or instant, or a non-scalar provider. This is a
     *   tampered or broken payload rather than a slot that went unavailable, so
     *   the rule fails the field rather than storing the silent non-booking.
     * - `ok`: a well-formed picked slot, returned as the array the availability
     *   check takes.
     *
     * @since 1.2.3
     *
     * @param  mixed  $value  The submitted booking_slot value.
     *
     * @return array{0: string, 1: array{service_slug: string, start_time: string, provider_id: scalar|null}|null} The status and, when `ok`, the slot.
     */
    private static function readSlot( mixed $value ): array
    {
        $raw = is_scalar( $value ) ? trim( (string) $value ) : '';

        if ( '' === $raw ) {
            return [ 'empty', null ];
        }

        $decoded = json_decode( $raw, true );

        // `json_decode` returns null for a bare instant, and a number for a
        // purely numeric one.
        if ( ! is_array( $decoded ) ) {
            return [ 'bare', null ];
        }

        $slug       = $decoded['service_slug'] ?? null;
        $start      = $decoded['start'] ?? null;
        $providerId = $decoded['provider_id'] ?? null;

        if ( ! is_string( $slug ) || ! is_string( $start )
            || '' === trim( $slug ) || '' === trim( $start )
            || ( null !== $providerId && ! is_scalar( $providerId ) ) ) {
            return [ 'malformed', null ];
        }

        return [ 'ok', [
            'service_slug' => trim( $slug ),
            'start_time'   => trim( $start ),
            'provider_id'  => $providerId,
        ] ];
    }
}
