<script setup>
import { computed, ref, watch } from 'vue'

/**
 * B3. Product card with volume selection.
 *
 * product: { id, name, brand, image, variants: [{ id, volume, price, oldPrice, stock }] }
 * Prices are integers in sum. The prop is never modified: all UI state is local.
 */
const props = defineProps({
  product: { type: Object, required: true },
})

const emit = defineEmits(['add-to-cart'])

const variants = computed(() => props.product.variants ?? [])

const isAvailable = (variant) => variant.stock > 0
const firstAvailable = () => variants.value.find(isAvailable) ?? null

const selectedId = ref(null)

// On open and whenever a different product is passed in: select the first volume in stock.
watch(
  () => props.product.id,
  () => {
    selectedId.value = firstAvailable()?.id ?? null
  },
  { immediate: true },
)

// The selected variant; falls back to the first one in stock if the chosen one sold out
// after a data refresh. null = nothing can be bought.
const selected = computed(() => {
  const chosen = variants.value.find((v) => v.id === selectedId.value)
  return chosen && isAvailable(chosen) ? chosen : firstAvailable()
})

// Variant whose price is shown: the selected one, or the first one if everything is out of stock.
const shown = computed(() => selected.value ?? variants.value[0] ?? null)

const oldPrice = computed(() => {
  const v = shown.value
  return v && v.oldPrice && v.oldPrice > v.price ? v.oldPrice : null
})

const discountPercent = computed(() =>
  oldPrice.value ? Math.round(((oldPrice.value - shown.value.price) / oldPrice.value) * 100) : 0,
)

// "45 000 сум". Formatted by hand (not Intl) so server and browser render the same string (SSR-safe);
// non-breaking spaces keep the number on one line.
const formatSum = (amount) => `${String(amount).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00A0')}\u00A0сум`

function select(variant) {
  if (isAvailable(variant)) {
    selectedId.value = variant.id
  }
}

function variantClass(variant) {
  if (variant.id === selected.value?.id) {
    return 'border-gray-900 bg-gray-900 text-white'
  }
  if (isAvailable(variant)) {
    return 'border-gray-300 bg-white text-gray-900 hover:border-gray-900'
  }
  return 'cursor-not-allowed border-dashed border-gray-200 bg-gray-50 text-gray-400 line-through'
}

function addToCart() {
  if (!selected.value) {
    return
  }
  emit('add-to-cart', {
    productId: props.product.id,
    variantId: selected.value.id,
    qty: 1,
  })
}
</script>

<template>
  <article
    class="flex w-full flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm sm:max-w-[380px]"
  >
    <img
      :src="product.image"
      :alt="product.name"
      loading="lazy"
      class="aspect-square w-full bg-gray-100 object-cover"
    />

    <div class="flex flex-1 flex-col gap-4 p-4">
      <div>
        <p class="text-xs font-medium tracking-wide text-gray-500 uppercase">{{ product.brand }}</p>
        <h3 class="mt-1 text-base leading-snug font-semibold text-gray-900">{{ product.name }}</h3>
      </div>

      <div v-if="variants.length" role="group" aria-label="Объём" class="flex flex-wrap gap-2">
        <button
          v-for="variant in variants"
          :key="variant.id"
          type="button"
          :disabled="!isAvailable(variant)"
          :aria-pressed="variant.id === selected?.id"
          :title="isAvailable(variant) ? undefined : 'Нет в наличии'"
          class="rounded-lg border px-3 py-1.5 text-sm transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gray-900"
          :class="variantClass(variant)"
          @click="select(variant)"
        >
          {{ variant.volume }}
        </button>
      </div>

      <div v-if="shown" class="flex flex-wrap items-baseline gap-x-2 gap-y-1">
        <span class="text-xl font-bold text-gray-900" data-test="price">{{ formatSum(shown.price) }}</span>
        <template v-if="oldPrice">
          <s class="text-sm text-gray-400" data-test="old-price">{{ formatSum(oldPrice) }}</s>
          <span
            v-if="discountPercent > 0"
            class="rounded-md bg-red-50 px-1.5 py-0.5 text-xs font-semibold text-red-600"
            data-test="discount"
          >
            −{{ discountPercent }}%
          </span>
        </template>
      </div>

      <button
        type="button"
        :disabled="!selected"
        class="mt-auto w-full rounded-xl px-4 py-3 text-sm font-semibold transition-colors enabled:bg-gray-900 enabled:text-white enabled:hover:bg-gray-700 disabled:cursor-not-allowed disabled:bg-gray-200 disabled:text-gray-500"
        data-test="add-to-cart"
        @click="addToCart"
      >
        {{ selected ? 'В корзину' : 'Нет в наличии' }}
      </button>
    </div>
  </article>
</template>
