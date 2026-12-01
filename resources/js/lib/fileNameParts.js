// Split a file name for display so that its end (where the number and the
// extension usually are) always stays visible, and only the start is cut with
// an ellipsis when the row is too narrow: "Concert - Magagnoli Bro…Number 5.mp4".
export const fileNameParts = (name, tailLength = 12) => {
  if (name.length <= tailLength * 2) {
    return { head: name, tail: '' }
  }
  return { head: name.slice(0, -tailLength), tail: name.slice(-tailLength) }
}
