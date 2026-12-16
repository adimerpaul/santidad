<template>
  <div class="wa-carousel" role="region" aria-label="Tarjetas de WhatsApp" tabindex="0">
    <section v-for="card in cards" :key="card.card_index">
      <img v-if="card.header?.image?.link?.startsWith('https://')" :src="card.header.image.link"
           alt="" loading="lazy" decoding="async" @error="$event.target.hidden = true" />
      <strong>{{ card.body?.text?.replace(/^\*|\*$/g, '') }}</strong>
      <template v-for="{ quick_reply: option } in card.action.buttons" :key="option.id">
        <button v-if="simulate" type="button" :disabled="disabled" @click="$emit('choose', option)">{{ option.title }}</button>
        <span v-else>{{ option.title }}</span>
      </template>
    </section>
  </div>
</template>

<script setup>
defineProps({ cards: { type: Array, required: true }, simulate: Boolean, disabled: Boolean })
defineEmits(['choose'])
</script>

<style scoped>
.wa-carousel {
  display: flex;
  gap: 10px;
  overflow-x: auto;
  scroll-snap-type: x mandatory;
  padding: 8px 0;
  white-space: normal;
}
section {
  flex: 0 0 min(220px, 88%);
  scroll-snap-align: start;
  overflow: hidden;
  border: 1px solid #d6e6e1;
  border-radius: 14px;
  background: white;
  display: flex;
  flex-direction: column;
}
img { width: 100%; aspect-ratio: 1200 / 630; object-fit: contain; }
strong { flex: 1; padding: 10px; color: #163442; }
button, span {
  border: 0;
  border-top: 1px solid #e4efec;
  background: white;
  color: #007568;
  text-align: center;
  font: inherit;
  font-weight: 600;
  padding: 9px 4px;
}
button:enabled { cursor: pointer; }
button:enabled:hover { background: #e5f7f1; }
button:disabled { opacity: .65; }
</style>
