<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SupplierCreateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'fname' => 'required|string|max:100',
            'lname' => 'required|string|max:100',
            'email' => 'required|email|unique:supplier,email',
            'phone' => ['required', 'string', 'regex:/^\+?[0-9 ]{9,15}$/', 'unique:supplier,phone'],
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'Taxcode' => 'nullable|string|max:20',
            'currentBalance' => 'nullable|numeric|min:0',
            'lead_time_days' => 'nullable|integer|min:0|max:365',
            'payment_terms' => 'nullable|string|max:100',
            'remarks' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'fname.required' => 'First name is required.',
            'lname.required' => 'Last name is required.',
            'email.required' => 'Email is required.',
            'email.email' => 'Enter valid email address.',
            'email.unique' => 'Email already exists.',
            'phone.required' => 'Phone number is required.',
            'phone.unique' => 'Phone number already exists.',
            'address.string' => 'Address must be a string.',
            'city.string' => 'City must be a string.',
            'postal_code.string' => 'Postal code must be a string.',
            'remarks.string' => 'Remarks must be a string.',
            'Taxcode.string' => 'Tax code must be a string.',
            'currentBalance.numeric' => 'Current balance must be a number.',
            'phone.regex' => 'Enter a valid phone number.',
        ];
    }
}
