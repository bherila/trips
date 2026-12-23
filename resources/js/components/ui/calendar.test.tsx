import { fireEvent, render, screen } from "@testing-library/react"

import { Calendar } from "@/components/ui/calendar"

test("calendar keeps day selection and month navigation working with custom controls", () => {
  const onSelect = jest.fn()

  render(
    <Calendar
      mode="single"
      defaultMonth={new Date(2026, 0, 1)}
      onSelect={onSelect}
    />
  )

  expect(screen.getByText("January 2026")).toBeInTheDocument()
  fireEvent.click(screen.getByText("15"))
  expect(onSelect).toHaveBeenCalledWith(
    new Date(2026, 0, 15),
    expect.any(Date),
    expect.any(Object),
    expect.any(Object)
  )

  fireEvent.click(screen.getByRole("button", { name: /next month/i }))
  expect(screen.getByText("February 2026")).toBeInTheDocument()
  fireEvent.click(screen.getByRole("button", { name: /previous month/i }))
  expect(screen.getByText("January 2026")).toBeInTheDocument()
})
