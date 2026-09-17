<label class="text-sm text-slate-700">Hari
    <select name="weekday" required class="block rounded-lg border-slate-300">
        @foreach (\App\Services\DoctorScheduleService::DAYS as $value => $name)
            <option value="{{ $value }}" @selected((int) ($editing ? old('weekday', $schedule?->weekday ?? 1) : $schedule?->weekday) === $value)>{{ $name }}</option>
        @endforeach
    </select>
</label>
<label class="text-sm text-slate-700">Mulai
    <input type="time" name="start_time" required step="60" class="block rounded-lg border-slate-300"
        value="{{ $editing ? old('start_time', substr($schedule?->start_time ?? '', 0, 5)) : substr($schedule?->start_time ?? '', 0, 5) }}">
</label>
<label class="text-sm text-slate-700">Selesai
    <input type="time" name="end_time" required step="60" class="block rounded-lg border-slate-300"
        value="{{ $editing ? old('end_time', substr($schedule?->end_time ?? '', 0, 5)) : substr($schedule?->end_time ?? '', 0, 5) }}">
</label>
