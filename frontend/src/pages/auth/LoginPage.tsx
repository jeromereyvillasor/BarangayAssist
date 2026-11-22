import { useEffect, useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { Link, Navigate, useNavigate, useSearchParams } from 'react-router-dom'
import { z } from 'zod'
import { Button } from '../../components/common/Button'
import { Container } from '../../components/common/Container'
import { Alert } from '../../components/feedback/Alert'
import { Field } from '../../components/forms/Field'
import { Input } from '../../components/forms/controls'
import { toApiError } from '../../services/api/client'
import { useAuthStore } from '../../store/authStore'
import { toast } from '../../store/toastStore'

const loginSchema = z.object({
  email: z.string().trim().min(1, 'Enter your email address.').email('Enter a valid email address.'),
  password: z.string().min(1, 'Enter your password.'),
})

type LoginValues = z.infer<typeof loginSchema>

/** Only allow redirects back into the staff workspace, never to another site. */
function safeRedirect(value: string | null): string {
  return value && value.startsWith('/staff') && !value.startsWith('//') ? value : '/staff'
}

export function LoginPage() {
  const navigate = useNavigate()
  const [params] = useSearchParams()
  const redirectTo = safeRedirect(params.get('redirect'))
  const { status, initialize, login } = useAuthStore()
  const [formError, setFormError] = useState<string | null>(null)
  const [showPassword, setShowPassword] = useState(false)

  const {
    register,
    handleSubmit,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<LoginValues>({ resolver: zodResolver(loginSchema), defaultValues: { email: '', password: '' } })

  useEffect(() => {
    void initialize()
  }, [initialize])

  if (status === 'authenticated') {
    return <Navigate to={redirectTo} replace />
  }

  async function onSubmit(values: LoginValues) {
    setFormError(null)
    try {
      const user = await login(values.email, values.password)
      toast.success(`Signed in as ${user.full_name}.`)
      navigate(redirectTo, { replace: true })
    } catch (error) {
      const apiError = toApiError(error)
      const fieldErrors = Object.entries(apiError.fieldErrors)
      if (apiError.status === 422 && fieldErrors.length > 0) {
        for (const [field, messages] of fieldErrors) {
          if (field === 'email' || field === 'password') setError(field, { message: messages[0] })
        }
      } else {
        setFormError(apiError.message)
      }
    }
  }

  return (
    <Container className="py-12 lg:py-20">
      <div className="grid gap-10 lg:grid-cols-[1fr_minmax(0,26rem)] lg:gap-16">
        <div className="max-w-lg">
          <p className="text-eyebrow text-brand">Staff workspace</p>
          <h1 className="text-title mt-1">Sign in to BarangayAssist</h1>
          <p className="mt-3 text-ink-muted">
            For authorized LGU and barangay personnel who review citizen concerns, confirm assignments, and evaluate event suggestions.
          </p>
          <div className="mt-8 border-t border-line pt-6 text-sm">
            <h2 className="font-semibold">Are you a resident?</h2>
            <p className="mt-1 text-ink-muted">
              You do not need an account. Submit a concern or event suggestion, then follow it with the reference number you receive.
            </p>
            <p className="mt-3">
              <Link to="/" className="font-medium">
                Go to the public site
              </Link>
            </p>
          </div>
        </div>

        <form onSubmit={handleSubmit(onSubmit)} noValidate className="border border-line bg-surface" aria-labelledby="login-heading">
          <div className="border-b border-line px-6 py-4">
            <h2 id="login-heading" className="text-heading">
              Staff sign-in
            </h2>
          </div>

          <div className="space-y-5 px-6 py-6">
            {formError && (
              <Alert tone="danger" title="Sign-in was not completed">
                {formError}
              </Alert>
            )}

            <Field label="Email address" required error={errors.email?.message}>
              {(props) => <Input {...props} {...register('email')} type="email" autoComplete="username" inputMode="email" />}
            </Field>

            <Field label="Password" required error={errors.password?.message}>
              {(props) => (
                <div className="relative">
                  <Input
                    {...props}
                    {...register('password')}
                    type={showPassword ? 'text' : 'password'}
                    autoComplete="current-password"
                    className="pr-16"
                  />
                  <button
                    type="button"
                    onClick={() => setShowPassword((v) => !v)}
                    className="absolute inset-y-0 right-0 px-3 text-[13px] font-medium text-brand hover:underline"
                    aria-label={showPassword ? 'Hide password' : 'Show password'}
                  >
                    {showPassword ? 'Hide' : 'Show'}
                  </button>
                </div>
              )}
            </Field>

            <Button type="submit" className="w-full" loading={isSubmitting}>
              Sign in
            </Button>

            <p className="text-xs text-ink-muted">
              Accounts are issued by the LGU administrator. Repeated failed attempts temporarily block sign-in.
            </p>
          </div>
        </form>
      </div>
    </Container>
  )
}
