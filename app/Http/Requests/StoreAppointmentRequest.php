<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreAppointmentRequest extends FormRequest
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
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'recipient_id' => 'required|integer|exists:users,id',
            'from' => 'required|string|date_format:Y-m-d H:i:s',
            'to' => 'required|string|date_format:Y-m-d H:i:s|after:from',
            'type' => 'required|in:online,in_person',
        ];
    }
}
