<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\FraudPartnerCredential;
use App\Models\User;
use App\Services\FraudCheck\FraudPartnerCredentialResolver;
use App\Services\FraudCheck\PathaoFraudChecker;
use App\Services\MerchantPortalContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A merchant owner adds their own Pathao merchant login. It joins the same
 * shared fraud-check pool the admin manages, after the admin's accounts.
 */
class PathaoCredentialController extends Controller
{
    private const COURIER = 'pathao';

    private const DEFAULT_PRIORITY = 100;

    public function __construct(
        private FraudPartnerCredentialResolver $resolver,
        private MerchantPortalContext $portalContext,
    ) {}

    /**
     * Props for the profile page. Null when this user may not manage it.
     *
     * @return array<string, mixed>|null
     */
    public static function presentFor(User $user): ?array
    {
        $resolver = app(FraudPartnerCredentialResolver::class);

        if (! app(MerchantPortalContext::class)->isMerchantOwner($user) || ! $resolver->merchantColumnReady()) {
            return null;
        }

        $row = FraudPartnerCredential::query()
            ->where('user_id', $user->id)
            ->where('courier', self::COURIER)
            ->first();

        if (! $row) {
            return ['saved' => false];
        }

        return [
            'saved' => true,
            'identifier' => (string) $row->identifier,
            'is_active' => (bool) $row->is_active,
            'last_used_at' => $row->last_used_at?->toIso8601String(),
            'last_success_at' => $row->last_success_at?->toIso8601String(),
            'last_error' => $row->last_error,
            'updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }

    public function update(Request $request): RedirectResponse
    {
        $merchant = $this->ownerOrAbort($request);

        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:191'],
            'password' => ['required', 'string', 'max:500'],
        ], [
            'identifier.required' => 'Enter your Pathao merchant email or phone.',
            'password.required' => 'Enter your Pathao password.',
        ]);

        $identifier = $this->normalizedLogin((string) $data['identifier']);
        $password = (string) $data['password'];

        $existing = FraudPartnerCredential::query()
            ->where('user_id', $merchant->id)
            ->where('courier', self::COURIER)
            ->first();

        $takenElsewhere = FraudPartnerCredential::query()
            ->where('courier', self::COURIER)
            ->where('identifier', $identifier)
            ->when($existing, fn ($query) => $query->whereKeyNot($existing->id))
            ->exists();

        if ($takenElsewhere) {
            throw ValidationException::withMessages([
                'identifier' => 'This Pathao account is already added.',
            ]);
        }

        $result = app(PathaoFraudChecker::class)->verifyMerchantLogin($identifier, $password);

        if ($result === 'unavailable') {
            throw ValidationException::withMessages([
                'identifier' => 'Pathao could not be reached to check this login. Please try again in a few minutes.',
            ]);
        }

        if ($result !== 'ok') {
            throw ValidationException::withMessages([
                'password' => 'Pathao did not accept this email and password. Please check them and try again.',
            ]);
        }

        $oldIdentifier = $existing?->identifier;
        $row = $existing ?? new FraudPartnerCredential;


        if (! $existing) {
            $row->user_id = $merchant->id;
            $row->courier = self::COURIER;
            $row->is_active = true;
            $row->priority = self::DEFAULT_PRIORITY;
        }

        // is_active and priority are the admin's; a merchant edit leaves them.
        $row->label = 'Merchant: '.($merchant->name ?: $merchant->email);
        $row->identifier = $identifier;
        $row->secret = $password;
        $row->last_error = null;
        $row->last_used_at = now();

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            // A second click or another store saved the same login a moment ago.
            throw ValidationException::withMessages([
                'identifier' => 'This Pathao account is already added.',
            ]);
        }

        if ($oldIdentifier !== null && $oldIdentifier !== $identifier) {
            $this->resolver->forgetSessionCache(self::COURIER, (string) $oldIdentifier);
        }

        return back()->with('status', 'pathao-credential-saved');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $merchant = $this->ownerOrAbort($request);

        $row = FraudPartnerCredential::query()
            ->where('user_id', $merchant->id)
            ->where('courier', self::COURIER)
            ->first();

        if ($row) {
            $this->resolver->forgetSessionCache(self::COURIER, (string) $row->identifier);
            $row->delete();
        }

        return back()->with('status', 'pathao-credential-removed');
    }

    /**
     * Pathao merchant logins are an email or a Bangladeshi mobile number.
     */
    private function normalizedLogin(string $value): string
    {
        $value = trim($value);

        if (filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return $this->resolver->normalizeIdentifier(self::COURIER, $value);
        }

        $digits = preg_replace('/\D/', '', $value) ?? '';

        if (str_starts_with($digits, '880') && strlen($digits) === 13) {
            $digits = '0'.substr($digits, 3);
        }

        if (preg_match('/^01[3-9]\d{8}$/', $digits)) {
            return $digits;
        }

        throw ValidationException::withMessages([
            'identifier' => 'Enter the email or mobile number you use to log in to Pathao.',
        ]);
    }

    private function ownerOrAbort(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User || ! $this->portalContext->isMerchantOwner($user)) {
            abort(403, 'Only the store owner can manage the Pathao login.');
        }

        if (! $this->resolver->merchantColumnReady()) {
            abort(503, 'This setting is not ready yet.');
        }

        return $user;
    }
}
