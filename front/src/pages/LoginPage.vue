<template>
  <q-layout>
    <q-page-container>
      <q-page class="window-height window-width flex flex-center holiday-scene">
        <!-- Guirnalda superior de luces navideñas -->
        <div class="holiday-garland" aria-hidden="true">
          <span
            v-for="n in 18"
            :key="`bulb-${n}`"
            class="garland-bulb"
            :class="`bulb-${(n % 4) + 1}`"
          />
        </div>

        <!-- Copos de nieve suaves (solo CSS, sin afectar rendimiento) -->
        <div class="snow-layer" aria-hidden="true">
          <span
            v-for="flake in snowflakes"
            :key="flake.id"
            class="snowflake"
            :style="flake.style"
          >{{ flake.char }}</span>
        </div>

        <!-- Resplandores decorativos de fondo -->
        <div class="ambient-glow glow-gold" aria-hidden="true" />
        <div class="ambient-glow glow-crimson" aria-hidden="true" />

        <q-card class="login-card shadow-24 q-pa-lg">
          <div class="card-festive-ribbon" aria-hidden="true" />

          <q-card-section class="text-center q-pb-none">
            <div class="festive-badge q-mb-sm">
              <span>🎄</span>
              <span>Felices Fiestas</span>
              <span>✨</span>
            </div>

            <div class="logo-container q-mb-md">
              <div class="logo-medallion">
                <span class="holly-sparkle" aria-hidden="true">❄️</span>
                <img
                  src="tienda-logo.png"
                  alt="Farmacias Santidad Divina"
                  class="logo-img"
                >
              </div>
            </div>

            <div class="welcome-title q-mb-xs">Bienvenido</div>
            <div class="brand-subtitle">Farmacias Santidad Divina</div>
            <div class="brand-tagline q-mb-sm">Precio Solidario</div>
          </q-card-section>

          <q-card-section class="q-pt-sm">
            <q-form @submit="login" class="q-gutter-y-md">
              <q-input
                v-model="username"
                label="Usuario / Email"
                outlined
                rounded
                dense
                bg-color="white"
                class="input-modern"
                lazy-rules
                :rules="[val => val.length > 0 || 'El usuario es requerido']"
              >
                <template v-slot:prepend>
                  <q-icon name="person_outline" color="teal-9" />
                </template>
              </q-input>

              <q-input
                :type="passwordVisible ? 'text' : 'password'"
                v-model="password"
                label="Contraseña"
                outlined
                rounded
                dense
                bg-color="white"
                class="input-modern"
                lazy-rules
                :rules="[val => val.length > 0 || 'La contraseña es requerida']"
              >
                <template v-slot:prepend>
                  <q-icon name="lock_outline" color="teal-9" />
                </template>
                <template v-slot:append>
                  <q-icon
                    class="cursor-pointer hover-effect"
                    @click="passwordVisible = !passwordVisible"
                    :name="passwordVisible ? 'visibility_off' : 'visibility'"
                    color="grey-6"
                  >
                    <q-tooltip>Mostrar contraseña</q-tooltip>
                  </q-icon>
                </template>
              </q-input>

              <div class="q-mt-lg">
                <q-btn
                  label="INGRESAR AL SISTEMA"
                  unelevated
                  rounded
                  size="lg"
                  :loading="loading"
                  class="full-width btn-holiday"
                  type="submit"
                >
                  <template v-slot:loading>
                    <q-spinner-facebook />
                  </template>
                </q-btn>
              </div>
            </q-form>
          </q-card-section>

          <q-card-section class="text-center q-pt-none q-mt-xs">
            <div class="holiday-wish q-mb-xs">
              ✨ Paz, salud y prosperidad en esta Navidad ✨
            </div>
            <div class="text-caption text-grey-6">
              © {{ new Date().getFullYear() }} Farmacias Santidad Divina · Sistema de Gestión
            </div>
          </q-card-section>
        </q-card>
      </q-page>
    </q-page-container>
  </q-layout>
</template>

<script>
const SNOW_COUNT = 26

export default {
  name: 'LoginPage',
  data () {
    return {
      username: '',
      password: '',
      loading: false,
      passwordVisible: false,
      snowflakes: Array.from({ length: SNOW_COUNT }, (_, idx) => {
        const left = ((idx * 37) % 98) + 1
        const duration = 9 + (idx % 8) * 1.6
        const delay = -((idx * 1.7) % 14)
        const size = 11 + (idx % 4) * 4
        const opacity = (0.28 + (idx % 5) * 0.12).toFixed(2)
        const chars = ['❄', '❅', '❆', '✦']
        return {
          id: idx,
          char: chars[idx % chars.length],
          style: {
            left: `${left}%`,
            fontSize: `${size}px`,
            opacity,
            animationDuration: `${duration}s`,
            animationDelay: `${delay}s`
          }
        }
      })
    }
  },
  mounted () {
    if (this.$store.isLoggedIn) {
      this.$router.push('/')
    }
  },
  methods: {
    login () {
      this.loading = true
      this.$axios.post('login', {
        email: this.username,
        password: this.password
      })
        .then(response => {
          this.$store.user = response.data.user
          this.$store.agencia_id = response.data.user.agencia_id
          this.$store.env = response.data.env
          this.$store.isLoggedIn = true
          this.$axios.defaults.headers.common.Authorization = `Bearer ${response.data.token}`
          localStorage.setItem('tokenSantidad', response.data.token)
          localStorage.setItem('agencia_id', response.data.user.agencia_id)
          this.$router.push('/')
        })
        .catch(error => {
          this.$q.notify({
            message: error.response?.data?.message || 'Error de conexión',
            color: 'negative',
            icon: 'o_report_problem',
            position: 'top',
            timeout: 2500
          })
        })
        .finally(() => {
          this.loading = false
        })
    }
  }
}
</script>

<style scoped>
/* Escena nocturna invernal / pino navideño elegante */
.holiday-scene {
  position: relative;
  overflow: hidden;
  padding: 16px;
  background:
    radial-gradient(circle at 18% 18%, rgba(245, 190, 92, 0.16) 0%, transparent 42%),
    radial-gradient(circle at 84% 80%, rgba(212, 42, 63, 0.18) 0%, transparent 45%),
    linear-gradient(140deg, #071b24 0%, #0d3230 48%, #133b4e 100%);
}

.ambient-glow {
  position: absolute;
  border-radius: 50%;
  filter: blur(70px);
  pointer-events: none;
  z-index: 0;
}
.glow-gold {
  width: 300px;
  height: 300px;
  top: -80px;
  left: -60px;
  background: rgba(251, 191, 36, 0.18);
}
.glow-crimson {
  width: 340px;
  height: 340px;
  bottom: -110px;
  right: -70px;
  background: rgba(220, 38, 38, 0.17);
}

/* Guirnalda de luces superiores */
.holiday-garland {
  position: absolute;
  top: 0;
  left: 0;
  right: 0;
  height: 28px;
  display: flex;
  justify-content: space-around;
  align-items: flex-start;
  padding: 0 12px;
  border-top: 2px solid rgba(255, 255, 255, 0.14);
  pointer-events: none;
  z-index: 1;
}
.garland-bulb {
  width: 9px;
  height: 13px;
  border-radius: 50% 50% 55% 55%;
  margin-top: 3px;
  position: relative;
  animation: twinkleBulb 2.8s ease-in-out infinite alternate;
}
.garland-bulb::before {
  content: '';
  position: absolute;
  top: -4px;
  left: 2px;
  width: 5px;
  height: 4px;
  border-radius: 2px 2px 0 0;
  background: #334155;
}
.bulb-1 {
  background: #fbbf24;
  box-shadow: 0 0 10px 2px rgba(251, 191, 36, 0.7);
  animation-delay: 0s;
}
.bulb-2 {
  background: #ef4444;
  box-shadow: 0 0 10px 2px rgba(239, 68, 68, 0.65);
  animation-delay: 0.7s;
}
.bulb-3 {
  background: #22c55e;
  box-shadow: 0 0 10px 2px rgba(34, 197, 94, 0.65);
  animation-delay: 1.4s;
}
.bulb-4 {
  background: #38bdf8;
  box-shadow: 0 0 10px 2px rgba(56, 189, 248, 0.65);
  animation-delay: 2.1s;
}

@keyframes twinkleBulb {
  0% { opacity: 0.45; transform: scale(0.92); }
  100% { opacity: 1; transform: scale(1.06); }
}

/* Nieve cayendo suavemente */
.snow-layer {
  position: absolute;
  inset: 0;
  pointer-events: none;
  z-index: 1;
}
.snowflake {
  position: absolute;
  top: -32px;
  color: #ffffff;
  user-select: none;
  text-shadow: 0 0 6px rgba(255, 255, 255, 0.55);
  animation-name: snowfall;
  animation-timing-function: linear;
  animation-iteration-count: infinite;
}

@keyframes snowfall {
  0% {
    transform: translate3d(0, -10px, 0) rotate(0deg);
  }
  50% {
    transform: translate3d(16px, 52vh, 0) rotate(180deg);
  }
  100% {
    transform: translate3d(-10px, 108vh, 0) rotate(360deg);
  }
}

/* Tarjeta principal con acento festivo dorado/carmesí */
.login-card {
  position: relative;
  z-index: 2;
  width: 100%;
  max-width: 410px;
  border-radius: 24px;
  overflow: hidden;
  background: rgba(255, 255, 255, 0.96);
  backdrop-filter: blur(12px);
  border: 1px solid rgba(251, 191, 36, 0.42);
  box-shadow:
    0 24px 54px rgba(3, 14, 21, 0.55),
    0 0 0 1px rgba(255, 255, 255, 0.5) inset;
}

.card-festive-ribbon {
  position: absolute;
  top: 0;
  left: 0;
  right: 0;
  height: 5px;
  background: linear-gradient(90deg, #b91c1c 0%, #d97706 32%, #0f766e 68%, #b91c1c 100%);
}

.festive-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 14px;
  border-radius: 999px;
  background: linear-gradient(90deg, #fef2f2 0%, #fffbeb 100%);
  border: 1px solid rgba(217, 119, 6, 0.35);
  color: #991b1b;
  font-size: 12px;
  font-weight: 700;
  letter-spacing: 0.3px;
}

/* Medallón del logo de la tienda web (logo.png) */
.logo-container {
  display: flex;
  justify-content: center;
}
.logo-medallion {
  position: relative;
  width: 112px;
  height: 112px;
  border-radius: 50%;
  background: #ffffff;
  padding: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 2px solid rgba(217, 119, 6, 0.45);
  box-shadow:
    0 10px 25px rgba(15, 118, 110, 0.16),
    0 0 0 5px rgba(254, 243, 199, 0.65);
  transition: transform 0.3s ease;
}
.logo-medallion:hover {
  transform: scale(1.04);
}
.holly-sparkle {
  position: absolute;
  top: -4px;
  right: -2px;
  width: 26px;
  height: 26px;
  border-radius: 50%;
  background: linear-gradient(135deg, #dc2626, #991b1b);
  color: #ffffff;
  font-size: 13px;
  display: grid;
  place-items: center;
  box-shadow: 0 3px 8px rgba(185, 28, 28, 0.35);
}
.logo-img {
  width: 100%;
  height: 100%;
  object-fit: contain;
  border-radius: 50%;
}

.welcome-title {
  font-size: 28px;
  line-height: 1.15;
  font-weight: 800;
  color: #0f3d4c;
  letter-spacing: -0.4px;
}
.brand-subtitle {
  font-size: 15.5px;
  font-weight: 700;
  color: #0f766e;
}
.brand-tagline {
  font-size: 12px;
  font-weight: 600;
  color: #b45309;
  letter-spacing: 0.6px;
  text-transform: uppercase;
}

/* Inputs modernos */
.input-modern :deep(.q-field__control) {
  border-radius: 14px;
  transition: all 0.25s ease;
}
.input-modern :deep(.q-field__control:hover) {
  background: #f8fafc;
}

/* Botón principal con toque navideño corporativo */
.btn-holiday {
  color: #ffffff;
  font-weight: 800;
  letter-spacing: 0.9px;
  background: linear-gradient(95deg, #0f766e 0%, #115e59 48%, #991b1b 100%);
  box-shadow: 0 8px 20px rgba(15, 118, 110, 0.32);
  transition: transform 0.2s ease, box-shadow 0.2s ease;
}
.btn-holiday:hover {
  transform: translateY(-2px);
  box-shadow: 0 12px 24px rgba(153, 27, 27, 0.32);
}

.holiday-wish {
  font-size: 12px;
  font-weight: 600;
  color: #92400e;
}

.hover-effect:hover {
  color: #0f766e;
}

@media (prefers-reduced-motion: reduce) {
  .snowflake,
  .garland-bulb {
    animation: none !important;
  }
}
</style>
