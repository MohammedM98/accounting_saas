import * as React from 'react';

// Stands in for the starter's `next-themes`: the `dark` class on <html>, which the components' `dark:`
// variant and the `.dark` tokens read. Light by default; v1 has no theme switch (decision 19), so the
// theme is not stored and only the dev pages change it.
export type Theme = 'light' | 'dark';

const ThemeContext = React.createContext<{ theme: Theme; setTheme: (theme: Theme) => void } | null>(null);

export function ThemeProvider({ children, defaultTheme = 'light' }: { children: React.ReactNode; defaultTheme?: Theme }) {
  const [theme, setTheme] = React.useState<Theme>(defaultTheme);

  React.useLayoutEffect(() => {
    document.documentElement.classList.toggle('dark', theme === 'dark');
  }, [theme]);

  const value = React.useMemo(() => ({ theme, setTheme }), [theme]);
  return <ThemeContext.Provider value={value}>{children}</ThemeContext.Provider>;
}

export function useTheme() {
  const context = React.useContext(ThemeContext);
  if (!context) throw new Error('useTheme needs a ThemeProvider (app/providers.tsx)');
  return context;
}
