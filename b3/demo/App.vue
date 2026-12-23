<script setup>
import { ref } from 'vue'
import ProductCard from '../ProductCard.vue'

// Demo page for manual checking of ProductCard (not part of the deliverable).
const products = [
  {
    id: 15,
    name: 'Шампунь восстанавливающий',
    brand: 'Demo Brand',
    image: '/img/demo-shampoo.svg',
    variants: [
      { id: 151, volume: '100 мл', price: 45000, oldPrice: 52000, stock: 4 },
      { id: 152, volume: '250 мл', price: 89000, oldPrice: null, stock: 0 },
      { id: 153, volume: '500 мл', price: 149000, oldPrice: null, stock: 12 },
    ],
  },
  {
    id: 16,
    name: 'Крем для рук питательный',
    brand: 'Other Brand',
    image: '/img/demo-cream.svg',
    variants: [
      { id: 161, volume: '30 мл', price: 20000, oldPrice: null, stock: 0 },
      { id: 162, volume: '50 мл', price: 28000, oldPrice: 35000, stock: 3 },
    ],
  },
  {
    id: 17,
    name: 'Маска для лица',
    brand: 'Demo Brand',
    image: '/img/demo-mask.svg',
    variants: [
      { id: 171, volume: '75 мл', price: 60000, oldPrice: null, stock: 0 },
      { id: 172, volume: '150 мл', price: 99000, oldPrice: 120000, stock: 0 },
    ],
  },
]

const current = ref(products[0])
const log = ref([])

function onAddToCart(payload) {
  log.value.unshift(JSON.stringify(payload))
}
</script>

<template>
  <main class="mx-auto flex min-h-screen max-w-5xl flex-col gap-6 bg-gray-50 p-4 sm:p-8">
    <div class="flex flex-wrap gap-2">
      <button
        v-for="p in products"
        :key="p.id"
        type="button"
        class="rounded-lg border px-3 py-1.5 text-sm"
        :class="p.id === current.id ? 'border-gray-900 bg-gray-900 text-white' : 'border-gray-300 bg-white'"
        @click="current = p"
      >
        {{ p.name }}
      </button>
    </div>

    <ProductCard :product="current" @add-to-cart="onAddToCart" />

    <section class="text-sm text-gray-600">
      <h2 class="font-semibold text-gray-900">add-to-cart events</h2>
      <p v-if="!log.length">none yet</p>
      <ol class="mt-1 list-decimal pl-5 font-mono">
        <li v-for="(entry, i) in log" :key="i">{{ entry }}</li>
      </ol>
    </section>
  </main>
</template>
