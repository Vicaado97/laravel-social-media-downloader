<fieldset class="delivery" id="{{ $group }}-delivery">
    <legend>How would you like your files?</legend>
    <div>
        <label>
            <input type="radio" name="{{ $group }}-format" value="files" checked>
            <span>Individual files<small>Save one at a time</small></span>
        </label>
        <label>
            <input type="radio" name="{{ $group }}-format" value="zip">
            <span>ZIP archive<small>{{ $group === 'profile' ? 'Grouped into parts' : 'Save them together' }}</small></span>
        </label>
    </div>
</fieldset>
