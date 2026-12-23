import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ProductCard from '../ProductCard.vue'

// Example product from the task.
const shampoo = () => ({
  id: 15,
  name: 'Шампунь восстанавливающий',
  brand: 'Demo Brand',
  image: '/img/demo-shampoo.jpg',
  variants: [
    { id: 151, volume: '100 мл', price: 45000, oldPrice: 52000, stock: 4 },
    { id: 152, volume: '250 мл', price: 89000, oldPrice: null, stock: 0 },
    { id: 153, volume: '500 мл', price: 149000, oldPrice: null, stock: 12 },
  ],
})

const deepFreeze = (obj) => {
  Object.values(obj).forEach((v) => v && typeof v === 'object' && deepFreeze(v))
  return Object.freeze(obj)
}

// Prices use non-breaking spaces; compare with ordinary ones.
const text = (wrapper) => wrapper.text().replace(/\u00A0/g, ' ')

const volumeButtons = (wrapper) => wrapper.findAll('[role="group"] button')
const pressed = (wrapper) => volumeButtons(wrapper).filter((b) => b.attributes('aria-pressed') === 'true')
const cartButton = (wrapper) => wrapper.find('[data-test="add-to-cart"]')

describe('ProductCard', () => {
  it('1) shows image, brand and name', () => {
    const wrapper = mount(ProductCard, { props: { product: shampoo() } })

    const img = wrapper.find('img')
    expect(img.attributes('src')).toBe('/img/demo-shampoo.jpg')
    expect(img.attributes('alt')).toBe('Шампунь восстанавливающий')
    expect(wrapper.text()).toContain('Demo Brand')
    expect(wrapper.find('h3').text()).toBe('Шампунь восстанавливающий')
  })

  it('2) shows a button per volume; out-of-stock volume is disabled and looks different', () => {
    const wrapper = mount(ProductCard, { props: { product: shampoo() } })
    const buttons = volumeButtons(wrapper)

    expect(buttons.map((b) => b.text())).toEqual(['100 мл', '250 мл', '500 мл'])
    expect(buttons[1].attributes('disabled')).toBeDefined()
    expect(buttons[1].classes()).toContain('line-through')
    expect(buttons[0].attributes('disabled')).toBeUndefined()
    expect(buttons[2].attributes('disabled')).toBeUndefined()
  })

  it('2) clicking an out-of-stock volume does not select it', async () => {
    const wrapper = mount(ProductCard, { props: { product: shampoo() } })

    await volumeButtons(wrapper)[1].trigger('click')

    expect(pressed(wrapper).map((b) => b.text())).toEqual(['100 мл'])
  })

  it('2) selected volume is highlighted, selection moves on click', async () => {
    const wrapper = mount(ProductCard, { props: { product: shampoo() } })
    expect(pressed(wrapper).map((b) => b.text())).toEqual(['100 мл'])
    expect(volumeButtons(wrapper)[0].classes()).toContain('bg-gray-900')

    await volumeButtons(wrapper)[2].trigger('click')

    expect(pressed(wrapper).map((b) => b.text())).toEqual(['500 мл'])
    expect(volumeButtons(wrapper)[2].classes()).toContain('bg-gray-900')
    expect(volumeButtons(wrapper)[0].classes()).not.toContain('bg-gray-900')
  })

  it('3) on open selects the first volume that is in stock', () => {
    const product = shampoo()
    product.variants[0].stock = 0 // 100 мл and 250 мл out of stock -> 500 мл

    const wrapper = mount(ProductCard, { props: { product } })

    expect(pressed(wrapper).map((b) => b.text())).toEqual(['500 мл'])
  })

  it('3) when product changes to another one, selection is made again', async () => {
    const wrapper = mount(ProductCard, { props: { product: shampoo() } })
    await volumeButtons(wrapper)[2].trigger('click') // user picked 500 мл

    await wrapper.setProps({
      product: {
        id: 16,
        name: 'Крем для рук',
        brand: 'Other Brand',
        image: '/img/cream.jpg',
        variants: [
          { id: 161, volume: '30 мл', price: 20000, oldPrice: null, stock: 0 },
          { id: 162, volume: '50 мл', price: 28000, oldPrice: 35000, stock: 3 },
        ],
      },
    })

    expect(pressed(wrapper).map((b) => b.text())).toEqual(['50 мл'])
    expect(text(wrapper)).toContain('28 000 сум')
    await cartButton(wrapper).trigger('click')
    expect(wrapper.emitted('add-to-cart').at(-1)).toEqual([{ productId: 16, variantId: 162, qty: 1 }])
  })

  it('3) switching to another product and back selects again (does not keep the old choice)', async () => {
    const cream = {
      id: 16,
      name: 'Крем для рук',
      brand: 'Other Brand',
      image: '/img/cream.jpg',
      variants: [{ id: 162, volume: '50 мл', price: 28000, oldPrice: null, stock: 3 }],
    }
    const wrapper = mount(ProductCard, { props: { product: shampoo() } })
    await volumeButtons(wrapper)[2].trigger('click') // user picked 500 мл

    await wrapper.setProps({ product: cream })
    await wrapper.setProps({ product: shampoo() })

    expect(pressed(wrapper).map((b) => b.text())).toEqual(['100 мл'])
  })

  it('4) shows price as "45 000 сум", old price crossed out and discount −13%', () => {
    const wrapper = mount(ProductCard, { props: { product: shampoo() } })

    expect(text(wrapper.find('[data-test="price"]'))).toBe('45 000 сум')
    expect(wrapper.find('s').exists()).toBe(true)
    expect(text(wrapper.find('[data-test="old-price"]'))).toBe('52 000 сум')
    expect(wrapper.find('[data-test="discount"]').text()).toBe('−13%') // (52000-45000)/52000 = 13.46% -> 13
  })

  it('4) without oldPrice there is no crossed-out price and no discount', async () => {
    const wrapper = mount(ProductCard, { props: { product: shampoo() } })

    await volumeButtons(wrapper)[2].trigger('click')

    expect(text(wrapper.find('[data-test="price"]'))).toBe('149 000 сум')
    expect(wrapper.find('[data-test="old-price"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="discount"]').exists()).toBe(false)
  })

  it('4) discount is rounded to an integer (half up)', () => {
    const product = shampoo()
    product.variants[0] = { ...product.variants[0], price: 35000, oldPrice: 40000 } // 12.5% -> 13
    const wrapper = mount(ProductCard, { props: { product } })

    expect(wrapper.find('[data-test="discount"]').text()).toBe('−13%')
  })

  it('5) "В корзину" emits add-to-cart with { productId, variantId, qty: 1 }', async () => {
    const wrapper = mount(ProductCard, { props: { product: shampoo() } })
    expect(cartButton(wrapper).text()).toBe('В корзину')

    await cartButton(wrapper).trigger('click')
    await volumeButtons(wrapper)[2].trigger('click')
    await cartButton(wrapper).trigger('click')

    expect(wrapper.emitted('add-to-cart')).toEqual([
      [{ productId: 15, variantId: 151, qty: 1 }],
      [{ productId: 15, variantId: 153, qty: 1 }],
    ])
  })

  it('5) nothing in stock: button disabled with "Нет в наличии", no event', async () => {
    const product = shampoo()
    product.variants.forEach((v) => (v.stock = 0))
    const wrapper = mount(ProductCard, { props: { product } })

    expect(cartButton(wrapper).text()).toBe('Нет в наличии')
    expect(cartButton(wrapper).attributes('disabled')).toBeDefined()
    expect(pressed(wrapper)).toHaveLength(0)

    await cartButton(wrapper).trigger('click')
    expect(wrapper.emitted('add-to-cart')).toBeUndefined()
  })

  it('6) full width on phones, at most 380px from the sm breakpoint', () => {
    const wrapper = mount(ProductCard, { props: { product: shampoo() } })

    expect(wrapper.classes()).toEqual(expect.arrayContaining(['w-full', 'sm:max-w-[380px]']))
  })

  it('does not modify the product prop', async () => {
    const product = deepFreeze(shampoo()) // any write would throw
    const before = JSON.stringify(product)
    const wrapper = mount(ProductCard, { props: { product } })

    await volumeButtons(wrapper)[2].trigger('click')
    await cartButton(wrapper).trigger('click')

    expect(JSON.stringify(product)).toBe(before)
  })
})
