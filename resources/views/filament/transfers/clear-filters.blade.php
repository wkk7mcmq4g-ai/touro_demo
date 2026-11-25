{{-- Transfers toolbar: «Καθαρισμός φίλτρων», shown while anything is filtered (ListTransfers::clearAllFilters).
     The header funnels' ticks are kept in the browser too (excel-and-widths), so they are emptied here first. --}}
@if ($this->hasActiveFilters())
    <button type="button" class="myat-quick-toggle myat-clear-filters" title="Καθαρισμός όλων των φίλτρων, της αναζήτησης και των φίλτρων στηλών"
            x-on:click="if (window.myatTables) window.myatTables.active[@js(str_replace('.', '_', $this->getName()))] = []; $wire.clearAllFilters()"
            wire:loading.attr="disabled" wire:target="clearAllFilters">
        <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4" />
        <span>Καθαρισμός φίλτρων</span>
    </button>
@endif
