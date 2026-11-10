import { Toaster } from './components/feedback/Toaster'
import { AppRouter } from './routes/AppRouter'

export default function App() {
  return (
    <>
      <AppRouter />
      <Toaster />
    </>
  )
}
