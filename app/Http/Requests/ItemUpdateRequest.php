<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class ItemUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'item_name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'serial_number' => 'nullable|string|max:100',
            'batch_number' => 'nullable|string|max:100',
            'barcode' => 'nullable|string|max:100',
            'supplier_id' => 'nullable|integer|exists:supplier,id,deleted_at,NULL',
            'brand_id' => 'nullable|integer|exists:brands,id,deleted_at,NULL',
            'category_id' => 'required|integer|exists:categories,id,deleted_at,NULL',
            'sub_category_id' => 'nullable|integer|exists:sub_categories,id,deleted_at,NULL',
            'cost_price' => 'nullable|numeric|min:0',
            'list_price' => 'nullable|numeric|min:0',
            'avg_price' => 'nullable|numeric|min:0',
            'unit_pack' => 'nullable|numeric|min:0',
            'unit_of_measure' => 'nullable|string|max:50',
            'group_code' => 'nullable|string|max:50',
            'type_code' => 'nullable|string|max:50',
            'price_level' => 'nullable|string|max:50',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
            'remove_image' => 'nullable|boolean',
            'reorder_level' => 'nullable|integer|min:0|max:100000',
            'track_expiry' => 'nullable|boolean',
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(
            response()->json([
                'success' => false,
                'message' => 'Validation Error',
                'errors' => $validator->errors(),
            ], 422)
        );
    }
}
