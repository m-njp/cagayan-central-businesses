<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreTranscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * One short recording from the browser's MediaRecorder: WebM or Ogg Opus in most browsers, MP4 in Safari. A file
     * reader can report an audio-only WebM or MP4 as video, so those are accepted too.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'audio' => [
                'required',
                'file',
                'max:'.config('cagayan.ask.audio_max_kb'),
                'mimetypes:audio/webm,audio/ogg,audio/mp4,audio/x-m4a,audio/mpeg,audio/wav,audio/x-wav,video/webm,video/mp4',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'audio.required' => __('Kita did not get a recording. Try again.'),
            'audio.max' => __('The recording is too long. Keep it under :seconds seconds.', ['seconds' => config('cagayan.ask.record_max_seconds')]),
            'audio.mimetypes' => __('Kita could not read that recording. Try again or type your question.'),
        ];
    }

    public function audio(): UploadedFile
    {
        /** @var UploadedFile */
        return $this->file('audio');
    }
}
